<?php

namespace Tests\Feature;

use App\Actions\AddOpeningStock;
use App\Actions\SaveProduct;
use App\Domain\Inventory\StockLedger;
use App\Domain\Parties\CustomerLedger;
use App\Enums\GstMode;
use App\Enums\RoleName;
use App\Models\Customer;
use App\Models\CustomerLedgerEntry;
use App\Models\InventoryMovement;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\SaleReturnItem;
use App\Models\StockBatch;
use App\Models\Store;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use LogicException;
use Tests\TestCase;

/**
 * Release audit (December 2026): tries to break sale returns, bill cancellation and udhar.
 * Rules under test: docs/BUSINESS_WORKFLOWS.md S7 (udhar) and S10 (returns, cancel); CLAUDE.md money/stock rules.
 */
class AuditReturnsUdharTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $cashier;

    private User $pharmacist;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-01 10:00', 'Asia/Kolkata'));
        $this->owner = $this->userWithRole(RoleName::Owner);
        $this->cashier = $this->userWithRole(RoleName::Cashier);
        $this->pharmacist = $this->userWithRole(RoleName::Pharmacist, ['is_pharmacist' => true]);
        $this->manager = $this->userWithRole(RoleName::StoreManager);
        $this->owner->store->update(['gst_mode' => GstMode::Regular, 'gstin' => '27AAAAA0000A1Z5']);
        $this->actingAs($this->cashier);
    }

    // ---- helpers ---------------------------------------------------------------------------------

    private function unit(string $code): int
    {
        return Unit::where('code', $code)->value('id');
    }

    private function tax(string $name): int
    {
        return TaxRate::where('name', $name)->value('id');
    }

    /** General goods at the given price (GST 5% included), one opening lot. */
    private function general(string $name = 'Dettol Soap', int $pricePaise = 5000, int $stock = 20): Product
    {
        $product = app(SaveProduct::class)->handle($this->owner, [
            'type' => 'general', 'name' => $name, 'tax_rate_id' => $this->tax('GST 5%'),
            'base_unit_id' => $this->unit('PCS'), 'mrp_paise' => $pricePaise, 'selling_price_paise' => $pricePaise,
        ]);
        app(AddOpeningStock::class)->handle($this->owner, $product, [['qty' => $stock, 'cost_paise' => (int) ($pricePaise * 0.9)]]);

        return $product;
    }

    private function sell(array $lines, array $extra = []): TestResponse
    {
        return $this->postJson('/api/v1/sales', $extra + ['ulid' => (string) Str::ulid(), 'lines' => $lines, 'payments' => []]);
    }

    private function bill(array $lines, array $extra = []): Sale
    {
        return Sale::findOrFail($this->sell($lines, $extra)->assertCreated()->json('id'));
    }

    private function cash(int $paise): array
    {
        return ['payments' => [['method' => 'cash', 'amount_paise' => $paise]]];
    }

    private function customer(array $attributes = [], ?int $storeId = null): Customer
    {
        $name = $attributes['name'] ?? 'Ramesh Patil';
        $mobile = $attributes['mobile'] ?? '9800000010';

        return Customer::create($attributes + [
            'ulid' => (string) Str::ulid(), 'store_id' => $storeId ?? $this->owner->store_id, 'name' => $name,
            'mobile' => $mobile, 'search_text' => strtolower($name).' '.$mobile,
        ])->refresh();
    }

    private function return(Sale $sale, array $lines, array $extra = [], ?string $key = null): TestResponse
    {
        return $this->postJson("/api/v1/sales/{$sale->id}/returns", $extra + ['lines' => $lines, 'reason' => 'Did not need it', 'refund_mode' => 'refund', 'refund_method' => 'cash'], ['Idempotency-Key' => $key ?? (string) Str::ulid()]);
    }

    private function cancel(Sale $sale, string $reason = 'Wrong bill', ?string $key = null): TestResponse
    {
        return $this->postJson("/api/v1/sales/{$sale->id}/cancel", ['reason' => $reason], ['Idempotency-Key' => $key ?? (string) Str::ulid()]);
    }

    private function pay(int $customerId, array $body, ?string $key = null): TestResponse
    {
        return $this->postJson("/api/v1/customers/{$customerId}/payments", $body + ['method' => 'cash'], ['Idempotency-Key' => $key ?? (string) Str::ulid()]);
    }

    private function keyed(string $uri, array $body = []): TestResponse
    {
        return $this->postJson($uri, $body, ['Idempotency-Key' => (string) Str::ulid()]);
    }

    private function sellable(Product $product): int
    {
        return (int) StockBatch::where('product_id', $product->id)->sum('qty_sellable');
    }

    private function unsellable(Product $product): int
    {
        return (int) StockBatch::where('product_id', $product->id)->sum('qty_unsellable');
    }

    private function ledgerTotal(int $customerId): int
    {
        return (int) CustomerLedgerEntry::where('customer_id', $customerId)->sum('debit_paise')
            - (int) CustomerLedgerEntry::where('customer_id', $customerId)->sum('credit_paise');
    }

    private function assertLedgersHealthy(): void
    {
        $this->assertSame([], app(StockLedger::class)->findMismatches(), 'stock cache disagrees with the movement ledger');
        $this->assertSame([], app(CustomerLedger::class)->findMismatches(), 'customer balance disagrees with the ledger');
    }

    private function stranger(): User
    {
        $stranger = User::factory()->create(['store_id' => Store::create(['name' => 'Other Shop'])->id]);
        $stranger->assignRole(RoleName::Owner->value);

        return $stranger->refresh();
    }

    // ---- returns: quantities ---------------------------------------------------------------------

    public function test_returning_more_than_was_sold_in_one_go_is_refused_and_writes_nothing(): void
    {
        $soap = $this->general();
        $sale = $this->bill([['product_id' => $soap->id, 'qty' => 3]], $this->cash(15000));

        $this->return($sale, [['line_no' => 1, 'qty' => 4]])->assertStatus(409)
            ->assertJsonPath('code', 'return_exceeds_sold')->assertJsonPath('can_return', 3)->assertJsonPath('line_no', 1);

        $this->assertSame(0, SaleReturn::count());
        $this->assertSame(0, Payment::where('direction', 'out')->count());
        $this->assertSame(0, InventoryMovement::where('type', 'customer_return')->count());
        $this->assertSame(17, $this->sellable($soap));
        $this->assertSame(0, $sale->items()->first()->returned_qty_base);
        $this->assertLedgersHealthy();
    }

    public function test_two_partial_returns_cannot_together_exceed_what_was_sold(): void
    {
        $soap = $this->general();
        $sale = $this->bill([['product_id' => $soap->id, 'qty' => 3]], $this->cash(15000));

        $this->return($sale, [['line_no' => 1, 'qty' => 2, 'bucket' => 'sellable']])->assertCreated()->assertJsonPath('totals.total_paise', 10000);
        $this->return($sale, [['line_no' => 1, 'qty' => 2, 'bucket' => 'sellable']])->assertStatus(409)
            ->assertJsonPath('code', 'return_exceeds_sold')->assertJsonPath('can_return', 1);
        $this->return($sale, [['line_no' => 1, 'qty' => 1, 'bucket' => 'sellable']])->assertCreated()->assertJsonPath('totals.total_paise', 5000);
        $this->return($sale, [['line_no' => 1, 'qty' => 1, 'bucket' => 'sellable']])->assertStatus(409)
            ->assertJsonPath('code', 'return_exceeds_sold')->assertJsonPath('can_return', 0);

        $this->assertSame(2, SaleReturn::count());
        $this->assertSame(3, $sale->items()->first()->returned_qty_base);
        $this->assertSame(20, $this->sellable($soap)); // everything is back on the shelf, not a piece more
        $this->assertSame(15000, (int) Payment::where('direction', 'out')->sum('amount_paise'));
        $this->getJson("/api/v1/sales/{$sale->id}")->assertOk()->assertJsonPath('can_return', false);
        $this->assertLedgersHealthy();
    }

    public function test_a_line_that_is_not_on_the_bill_is_refused_even_beside_a_good_line(): void
    {
        $soap = $this->general();
        $sale = $this->bill([['product_id' => $soap->id, 'qty' => 2]], $this->cash(10000));

        $this->return($sale, [['line_no' => 2, 'qty' => 1]])->assertStatus(409)->assertJsonPath('code', 'line_not_on_bill')->assertJsonPath('line_no', 2);
        // A good line next to a bad one must not be returned half-way: all or nothing.
        $this->return($sale, [['line_no' => 1, 'qty' => 1], ['line_no' => 9, 'qty' => 1]])->assertStatus(409)->assertJsonPath('code', 'line_not_on_bill');
        $this->postJson("/api/v1/sales/{$sale->id}/returns/preview", ['lines' => [['line_no' => 3, 'qty' => 1]]])->assertStatus(409)->assertJsonPath('code', 'line_not_on_bill');

        $this->assertSame(0, SaleReturn::count());
        $this->assertSame(0, $sale->items()->first()->returned_qty_base);
        $this->assertSame(18, $this->sellable($soap));
        $this->assertLedgersHealthy();
    }

    public function test_zero_and_negative_return_quantities_are_refused(): void
    {
        $soap = $this->general();
        $sale = $this->bill([['product_id' => $soap->id, 'qty' => 2]], $this->cash(10000));

        $this->return($sale, [['line_no' => 1, 'qty' => 0]])->assertStatus(409)->assertJsonPath('code', 'nothing_to_return');
        $this->return($sale, [['line_no' => 1, 'qty' => -1]])->assertUnprocessable();
        $this->return($sale, [['line_no' => 1, 'qty' => -1000000]])->assertUnprocessable();
        $this->return($sale, [['line_no' => 1, 'qty' => '1e3']])->assertUnprocessable();
        $this->return($sale, [['line_no' => 1, 'qty' => null]])->assertUnprocessable();

        $this->assertSame(0, SaleReturn::count());
        $this->assertSame(0, SaleReturnItem::count());
        $this->assertSame(0, Payment::where('direction', 'out')->count());
        $this->assertSame(18, $this->sellable($soap));
        $this->assertLedgersHealthy();
    }

    // ---- returns: money ---------------------------------------------------------------------------

    public function test_a_return_is_priced_at_the_bill_rate_after_the_product_price_changed(): void
    {
        $soap = $this->general('Dettol Soap', 5000);
        $sale = $this->bill([['product_id' => $soap->id, 'qty' => 2]], $this->cash(10000));

        // The shop raises the price before the customer comes back. The credit note must still use Rs 50.
        $soap->update(['selling_price_paise' => 8000, 'mrp_paise' => 8000]);
        $this->postJson("/api/v1/sales/{$sale->id}/returns/preview", ['lines' => [['line_no' => 1, 'qty' => 1]]])->assertOk()->assertJsonPath('totals.total_paise', 5000);
        $this->return($sale, [['line_no' => 1, 'qty' => 1]])->assertCreated()->assertJsonPath('totals.total_paise', 5000)->assertJsonPath('items.0.line_total_paise', 5000);
        $this->assertSame(5000, Payment::where('direction', 'out')->firstOrFail()->amount_paise);

        // And a price cut does not shrink what the customer gets back either.
        $soap->update(['selling_price_paise' => 1000, 'mrp_paise' => 1000]);
        $this->return($sale, [['line_no' => 1, 'qty' => 1]])->assertCreated()->assertJsonPath('totals.total_paise', 5000);
        $this->assertSame(10000, (int) Payment::where('direction', 'out')->sum('amount_paise'));

        // The credit note carries the cost of the batch that was sold, for profit reports.
        $this->assertSame(4500, SaleReturnItem::first()->cost_paise);
    }

    public function test_refunds_across_every_return_on_a_bill_never_exceed_the_bill_total(): void
    {
        // Rs 33.50 x 3 = Rs 100.50 -> Rs 101 on the bill. Each third alone rounds to Rs 34; three of them would be Rs 102.
        $soap = $this->general('Half Soap', 3350);
        $sale = $this->bill([['product_id' => $soap->id, 'qty' => 3]], $this->cash(10100));
        $this->assertSame(10100, $sale->total_paise);

        $given = [];
        foreach ([1, 1, 1] as $qty) {
            $given[] = $this->return($sale, [['line_no' => 1, 'qty' => $qty]])->assertCreated()->json('totals.total_paise');
        }
        $this->assertSame($sale->total_paise, array_sum($given));
        $this->assertSame($sale->total_paise, (int) Payment::where('direction', 'out')->sum('amount_paise'));
        $this->assertSame($sale->total_paise, (int) SaleReturn::where('sale_id', $sale->id)->sum('total_paise'));
        foreach ($given as $part) {
            $this->assertGreaterThanOrEqual(0, $part);
        }
    }

    public function test_a_cash_refund_on_an_udhar_bill_never_pays_out_more_than_was_actually_paid_on_it(): void
    {
        // Rs 300 bill, Rs 100 paid in cash, Rs 200 on udhar. The customer brings everything back and asks for cash.
        $soap = $this->general();
        $ramesh = $this->customer();
        $sale = $this->bill([['product_id' => $soap->id, 'qty' => 6]], ['customer_id' => $ramesh->id] + $this->cash(10000));
        $this->assertSame(20000, $ramesh->refresh()->balance_paise);

        $response = $this->return($sale, [['line_no' => 1, 'qty' => 6, 'bucket' => 'sellable']], ['refund_mode' => 'refund', 'refund_method' => 'cash']);

        $cashOut = (int) Payment::where('direction', 'out')->sum('amount_paise');
        $owed = $ramesh->refresh()->balance_paise;
        // D-079 (2026-12-25): cash back is capped at what was actually paid on the bill; the rest comes off the udhar.
        $this->assertLessThanOrEqual($sale->paid_paise, $cashOut,
            'Rs '.($cashOut / 100).' left the drawer although only Rs '.($sale->paid_paise / 100).' was ever paid on this bill (customer still owes Rs '.($owed / 100).')');
        $this->assertLessThanOrEqual(0, $owed, 'the customer still owes money for goods he has given back');
        $this->assertSame(30000, $cashOut + (20000 - $owed), 'the whole bill must come back to the customer, in cash and udhar together');
        $this->assertContains($response->status(), [201, 409]);
        $this->assertLedgersHealthy();
    }

    public function test_return_of_an_udhar_bill_as_account_credit_moves_the_balance_not_the_cash(): void
    {
        $soap = $this->general();
        $ramesh = $this->customer();
        $sale = $this->bill([['product_id' => $soap->id, 'qty' => 4]], ['customer_id' => $ramesh->id]); // Rs 200, all udhar
        $this->assertSame(20000, $ramesh->refresh()->balance_paise);

        $this->return($sale, [['line_no' => 1, 'qty' => 2, 'bucket' => 'sellable']], ['refund_mode' => 'account_credit', 'refund_method' => null])
            ->assertCreated()->assertJsonPath('refund_mode', 'account_credit')->assertJsonPath('refund_method', null)->assertJsonPath('customer.balance_paise', 10000);

        $this->assertSame(10000, $ramesh->refresh()->balance_paise);
        $this->assertSame(0, Payment::where('direction', 'out')->count(), 'no cash may leave the drawer on an account credit');
        $entry = CustomerLedgerEntry::where('customer_id', $ramesh->id)->where('type', 'return')->firstOrFail();
        $this->assertSame([0, 10000, 10000], [$entry->debit_paise, $entry->credit_paise, $entry->balance_after_paise]);
        $this->assertSame((new SaleReturn)->getMorphClass(), $entry->source_type);
        $this->assertSame($this->ledgerTotal($ramesh->id), $ramesh->balance_paise);
        $this->assertSame(18, $this->sellable($soap));
        $this->assertLedgersHealthy();
    }

    // ---- returns: stock buckets ------------------------------------------------------------------

    public function test_goods_returned_as_not_sellable_cannot_be_sold_afterwards(): void
    {
        $soap = $this->general('Dettol Soap', 5000, 20);
        $sale = $this->bill([['product_id' => $soap->id, 'qty' => 2]], $this->cash(10000));
        $this->assertSame(18, $this->sellable($soap));

        $this->return($sale, [['line_no' => 1, 'qty' => 2, 'bucket' => 'unsellable']], ['reason' => 'Damaged wrapper'])->assertCreated()->assertJsonPath('items.0.bucket', 'unsellable');
        $this->assertSame(18, $this->sellable($soap));
        $this->assertSame(2, $this->unsellable($soap));
        $movement = InventoryMovement::where('type', 'customer_return')->firstOrFail();
        $this->assertSame(['unsellable', 2], [$movement->bucket, $movement->qty_delta]);

        // The set-aside pieces are not for sale: 19 cannot be sold, 18 can.
        $this->sell([['product_id' => $soap->id, 'qty' => 19]], $this->cash(95000))->assertStatus(409)->assertJsonPath('code', 'insufficient_stock');
        $this->assertSame(18, $this->sellable($soap));
        $this->sell([['product_id' => $soap->id, 'qty' => 18]], $this->cash(90000))->assertCreated();
        $this->assertSame(0, $this->sellable($soap));
        $this->assertSame(2, $this->unsellable($soap));
        $this->sell([['product_id' => $soap->id, 'qty' => 1]], $this->cash(5000))->assertStatus(409)->assertJsonPath('code', 'insufficient_stock');
        $this->assertLedgersHealthy();
    }

    // ---- cancel ----------------------------------------------------------------------------------

    public function test_cancelling_a_bill_that_already_has_a_return_is_refused(): void
    {
        $soap = $this->general();
        $sale = $this->bill([['product_id' => $soap->id, 'qty' => 3]], $this->cash(15000));
        $this->return($sale, [['line_no' => 1, 'qty' => 1, 'bucket' => 'sellable']])->assertCreated();

        $this->actingAs($this->owner);
        $this->cancel($sale)->assertStatus(409)->assertJsonPath('code', 'has_returns');
        $this->assertSame('completed', $sale->refresh()->status);
        $this->assertSame(18, $this->sellable($soap)); // 20 - 3 + 1
        $this->assertSame(0, InventoryMovement::where('type', 'sale_cancel')->count());
        $this->assertSame(1, Payment::where('direction', 'out')->count()); // the return's refund only
        $this->getJson("/api/v1/sales/{$sale->id}")->assertOk()->assertJsonPath('can_cancel', false)->assertJsonPath('can_return', true);
        $this->assertLedgersHealthy();
    }

    public function test_cancelling_twice_undoes_the_bill_once_only(): void
    {
        $soap = $this->general();
        $ramesh = $this->customer();
        $sale = $this->bill([['product_id' => $soap->id, 'qty' => 4]], ['customer_id' => $ramesh->id] + $this->cash(5000)); // Rs 200: 50 paid, 150 udhar
        $this->assertSame(15000, $ramesh->refresh()->balance_paise);

        $this->actingAs($this->owner);
        $this->cancel($sale)->assertOk()->assertJsonPath('status', 'cancelled');
        $this->cancel($sale, 'again, with a fresh key')->assertStatus(409)->assertJsonPath('code', 'bill_cancelled');
        $this->cancel($sale, 'and once more')->assertStatus(409)->assertJsonPath('code', 'bill_cancelled');

        $this->assertSame(20, $this->sellable($soap), 'stock must come back exactly once');
        $this->assertSame(1, InventoryMovement::where('type', 'sale_cancel')->count());
        $this->assertSame(5000, (int) Payment::where('direction', 'out')->sum('amount_paise'), 'the refund must be recorded once');
        $this->assertSame(0, $ramesh->refresh()->balance_paise);
        $this->assertSame(1, CustomerLedgerEntry::where('customer_id', $ramesh->id)->where('type', 'reversal')->count());
        $this->assertSame($this->ledgerTotal($ramesh->id), $ramesh->balance_paise);
        $this->assertLedgersHealthy();
    }

    public function test_a_bill_of_another_store_cannot_be_cancelled_or_returned_and_is_not_even_visible(): void
    {
        $soap = $this->general();
        $sale = $this->bill([['product_id' => $soap->id, 'qty' => 1]], $this->cash(5000));

        $this->actingAs($this->stranger());
        $this->cancel($sale)->assertNotFound();
        $this->return($sale, [['line_no' => 1, 'qty' => 1]])->assertNotFound();
        $this->postJson("/api/v1/sales/{$sale->id}/returns/preview", ['lines' => [['line_no' => 1, 'qty' => 1]]])->assertNotFound();
        $this->getJson("/api/v1/sales/{$sale->id}")->assertNotFound();

        $this->assertSame('completed', $sale->refresh()->status);
        $this->assertSame(19, $this->sellable($soap));
        $this->assertSame(0, SaleReturn::count());
    }

    public function test_cancel_and_return_need_their_own_permissions(): void
    {
        $soap = $this->general();
        $sale = $this->bill([['product_id' => $soap->id, 'qty' => 2]], $this->cash(10000));
        $lines = [['line_no' => 1, 'qty' => 1]];

        // sales.cancel: not the cashier, not the pharmacist, not the store manager.
        $this->cancel($sale)->assertForbidden();
        $this->actingAs($this->pharmacist);
        $this->cancel($sale)->assertForbidden();
        $this->actingAs($this->manager);
        $this->cancel($sale)->assertForbidden();
        // sales.return: the store manager has no sales rights at all.
        $this->return($sale, $lines)->assertForbidden();
        $this->postJson("/api/v1/sales/{$sale->id}/returns/preview", ['lines' => $lines])->assertForbidden();
        // Someone with no role at all.
        $nobody = User::factory()->create(['store_id' => $this->owner->store_id]);
        $this->actingAs($nobody->refresh());
        $this->cancel($sale)->assertForbidden();
        $this->return($sale, $lines)->assertForbidden();

        $this->assertSame('completed', $sale->refresh()->status);
        $this->assertSame(0, SaleReturn::count());
        $this->assertSame(18, $this->sellable($soap));
        $this->assertSame(0, Payment::where('direction', 'out')->count());
    }

    public function test_cancel_and_return_need_an_idempotency_key_and_refuse_a_key_used_elsewhere(): void
    {
        $soap = $this->general();
        $a = $this->bill([['product_id' => $soap->id, 'qty' => 1]], $this->cash(5000));
        $b = $this->bill([['product_id' => $soap->id, 'qty' => 1]], $this->cash(5000));
        $c = $this->bill([['product_id' => $soap->id, 'qty' => 2]], $this->cash(10000));

        // No key: refused before anything happens.
        $this->postJson("/api/v1/sales/{$c->id}/returns", ['lines' => [['line_no' => 1, 'qty' => 1]], 'reason' => 'x', 'refund_mode' => 'refund', 'refund_method' => 'cash'])
            ->assertStatus(400)->assertJsonPath('code', 'idempotency_key_missing');
        $this->postJson("/api/v1/sales/{$c->id}/returns", ['lines' => [['line_no' => 1, 'qty' => 1]], 'reason' => 'x', 'refund_mode' => 'refund', 'refund_method' => 'cash'], ['Idempotency-Key' => ''])
            ->assertStatus(400)->assertJsonPath('code', 'idempotency_key_missing');
        $this->actingAs($this->owner);
        $this->postJson("/api/v1/sales/{$a->id}/cancel", ['reason' => 'x'])->assertStatus(400)->assertJsonPath('code', 'idempotency_key_missing');
        $this->assertSame('completed', $a->refresh()->status);
        $this->assertSame(0, SaleReturn::count());

        // The same key replays; the same key on another bill is refused.
        $this->cancel($a, 'Wrong bill', 'audit-key-1')->assertOk();
        $this->cancel($a, 'Wrong bill', 'audit-key-1')->assertOk()->assertHeader('Idempotency-Replayed', 'true');
        $this->cancel($b, 'Wrong bill', 'audit-key-1')->assertUnprocessable()->assertJsonPath('code', 'idempotency_key_reused');
        $this->assertSame('completed', $b->refresh()->status);
        $this->return($c, [['line_no' => 1, 'qty' => 1]], [], 'audit-key-1')->assertUnprocessable()->assertJsonPath('code', 'idempotency_key_reused');
        $this->assertSame(0, SaleReturn::count());

        // One return, replayed, is one return; its key cannot then cancel another bill.
        $first = $this->return($c, [['line_no' => 1, 'qty' => 1]], [], 'audit-key-2')->assertCreated();
        $this->return($c, [['line_no' => 1, 'qty' => 1]], [], 'audit-key-2')->assertCreated()->assertHeader('Idempotency-Replayed', 'true')->assertJsonPath('return_no', $first->json('return_no'));
        $this->cancel($b, 'Wrong bill', 'audit-key-2')->assertUnprocessable()->assertJsonPath('code', 'idempotency_key_reused');
        $this->assertSame(1, SaleReturn::count());
        $this->assertSame(1, $c->items()->first()->returned_qty_base);
        $this->assertSame(1, InventoryMovement::where('type', 'sale_cancel')->count());
        $this->assertLedgersHealthy();
    }

    // ---- udhar: payments --------------------------------------------------------------------------

    public function test_a_payment_larger_than_the_balance_is_kept_as_an_advance_and_used_by_the_next_bill(): void
    {
        // S7.4: an advance makes the balance negative (the shop owes the customer) and later bills use it up.
        $soap = $this->general();
        $ramesh = $this->customer();
        $this->bill([['product_id' => $soap->id, 'qty' => 2]], ['customer_id' => $ramesh->id]); // owes Rs 100

        $this->pay($ramesh->id, ['amount_paise' => 15000])->assertCreated()->assertJsonPath('balance_paise', -5000);
        $this->assertSame(-5000, $ramesh->refresh()->balance_paise);
        $this->assertSame(15000, Payment::where('direction', 'in')->where('party_id', $ramesh->id)->whereNull('payable_type')->firstOrFail()->amount_paise);
        // An advance is not "owing": it leaves the owing list and totals.
        $this->getJson('/api/v1/customers?owing=1')->assertOk()->assertJsonPath('total_owed_paise', 0)->assertJsonPath('customers_owing', 0);

        $this->sell([['product_id' => $soap->id, 'qty' => 3]], ['customer_id' => $ramesh->id])->assertCreated()->assertJsonPath('customer.balance_paise', 10000);
        $this->assertSame(10000, $ramesh->refresh()->balance_paise);
        $this->assertSame($this->ledgerTotal($ramesh->id), $ramesh->balance_paise);
        $this->assertLedgersHealthy();
    }

    public function test_zero_negative_and_malformed_payments_are_refused_and_post_nothing(): void
    {
        $ramesh = $this->customer();
        $this->bill([['product_id' => $this->general()->id, 'qty' => 2]], ['customer_id' => $ramesh->id]); // owes Rs 100
        $entries = CustomerLedgerEntry::count();

        $this->pay($ramesh->id, ['amount_paise' => 0])->assertUnprocessable();
        $this->pay($ramesh->id, ['amount_paise' => -100])->assertUnprocessable();
        $this->pay($ramesh->id, ['amount_paise' => 10.5])->assertUnprocessable();
        $this->pay($ramesh->id, ['amount_paise' => '100abc'])->assertUnprocessable();
        $this->pay($ramesh->id, ['amount_paise' => 1000000001])->assertUnprocessable();
        $this->pay($ramesh->id, [])->assertUnprocessable();
        $this->pay($ramesh->id, ['amount_paise' => 100, 'method' => 'gold'])->assertUnprocessable();
        $this->postJson("/api/v1/customers/{$ramesh->id}/payments", ['amount_paise' => 100, 'method' => 'cash'])->assertStatus(400)->assertJsonPath('code', 'idempotency_key_missing');

        // The store manager may not take udhar money.
        $this->actingAs($this->manager);
        $this->pay($ramesh->id, ['amount_paise' => 100])->assertForbidden();

        $this->assertSame(10000, $ramesh->refresh()->balance_paise);
        $this->assertSame($entries, CustomerLedgerEntry::count());
        $this->assertSame(0, Payment::whereNull('payable_type')->count());
        $this->assertLedgersHealthy();
    }

    public function test_a_payment_cannot_be_reversed_twice(): void
    {
        $this->actingAs($this->owner);
        $id = $this->keyed('/api/v1/customers', ['name' => 'Ganesh', 'opening_balance_paise' => 50000])->assertCreated()->json('id');
        $this->pay($id, ['amount_paise' => 20000])->assertCreated()->assertJsonPath('balance_paise', 30000);
        $payment = CustomerLedgerEntry::where('customer_id', $id)->where('type', 'payment')->firstOrFail();

        $this->keyed("/api/v1/customers/{$id}/entries/{$payment->id}/reverse", ['reason' => 'Wrong customer'])->assertCreated()->assertJsonPath('balance_paise', 50000);
        $this->keyed("/api/v1/customers/{$id}/entries/{$payment->id}/reverse", ['reason' => 'Wrong customer again'])->assertStatus(409)->assertJsonPath('code', 'entry_already_reversed');
        $this->keyed("/api/v1/customers/{$id}/entries/{$payment->id}/reverse", ['reason' => 'Third time'])->assertStatus(409)->assertJsonPath('code', 'entry_already_reversed');

        $this->assertSame(50000, Customer::find($id)->balance_paise);
        $this->assertSame(1, CustomerLedgerEntry::where('reverses_id', $payment->id)->count());
        $this->assertSame(1, Payment::where('direction', 'out')->count(), 'the mirrored cash-out must exist once');
        $this->assertSame(1, Payment::where('direction', 'in')->count());
        $this->getJson("/api/v1/customers/{$id}")->assertOk()->assertJsonPath('entries.1.type', 'payment')->assertJsonPath('entries.1.reversible', false);
        $this->assertLedgersHealthy();
    }

    public function test_a_reversal_or_a_credit_note_entry_cannot_itself_be_reversed(): void
    {
        $this->actingAs($this->owner);
        $soap = $this->general();
        $id = $this->keyed('/api/v1/customers', ['name' => 'Ganesh', 'opening_balance_paise' => 50000])->assertCreated()->json('id');
        $this->pay($id, ['amount_paise' => 20000])->assertCreated();
        $payment = CustomerLedgerEntry::where('customer_id', $id)->where('type', 'payment')->firstOrFail();
        $this->keyed("/api/v1/customers/{$id}/entries/{$payment->id}/reverse", ['reason' => 'Wrong customer'])->assertCreated();
        $reversal = CustomerLedgerEntry::where('customer_id', $id)->where('type', 'reversal')->firstOrFail();

        // Undoing the undo would be an edit by the back door: the payment must be entered again instead.
        $this->keyed("/api/v1/customers/{$id}/entries/{$reversal->id}/reverse", ['reason' => 'Changed my mind'])->assertStatus(409)->assertJsonPath('code', 'entry_not_reversible');
        $this->assertSame(50000, Customer::find($id)->balance_paise);

        // A credit note's ledger line is undone only through the goods, never from the statement.
        $sale = $this->bill([['product_id' => $soap->id, 'qty' => 2]], ['customer_id' => $id]);
        $this->return($sale, [['line_no' => 1, 'qty' => 1, 'bucket' => 'sellable']], ['refund_mode' => 'account_credit'])->assertCreated();
        $credit = CustomerLedgerEntry::where('customer_id', $id)->where('type', 'return')->firstOrFail();
        $this->keyed("/api/v1/customers/{$id}/entries/{$credit->id}/reverse", ['reason' => 'Changed my mind'])->assertStatus(409)->assertJsonPath('code', 'entry_not_reversible');
        $saleEntry = CustomerLedgerEntry::where('customer_id', $id)->where('type', 'sale')->firstOrFail();
        $this->keyed("/api/v1/customers/{$id}/entries/{$saleEntry->id}/reverse", ['reason' => 'Changed my mind'])->assertStatus(409)->assertJsonPath('code', 'entry_not_reversible');

        $this->assertSame(55000, Customer::find($id)->balance_paise); // 50000 + 10000 bill - 5000 credit note
        $statement = $this->getJson("/api/v1/customers/{$id}")->assertOk()->json('entries');
        foreach ($statement as $entry) {
            if (in_array($entry['type'], ['reversal', 'return', 'sale'], true)) {
                $this->assertFalse($entry['reversible'], "{$entry['type']} entries are not reversible from the statement");
            }
        }
        $this->assertLedgersHealthy();
    }

    public function test_adjustments_need_a_real_reason_a_positive_amount_and_the_permission(): void
    {
        $this->actingAs($this->owner);
        $id = $this->keyed('/api/v1/customers', ['name' => 'Anganwadi', 'opening_balance_paise' => 100000])->assertCreated()->json('id');

        $this->keyed("/api/v1/customers/{$id}/adjustments", ['direction' => 'down', 'amount_paise' => 500])->assertUnprocessable();
        $this->keyed("/api/v1/customers/{$id}/adjustments", ['direction' => 'down', 'amount_paise' => 500, 'reason' => ''])->assertUnprocessable();
        $this->keyed("/api/v1/customers/{$id}/adjustments", ['direction' => 'down', 'amount_paise' => 500, 'reason' => 'ok'])->assertUnprocessable(); // too short
        $this->keyed("/api/v1/customers/{$id}/adjustments", ['direction' => 'down', 'amount_paise' => 500, 'reason' => str_repeat('x', 301)])->assertUnprocessable();
        $this->keyed("/api/v1/customers/{$id}/adjustments", ['direction' => 'down', 'amount_paise' => 0, 'reason' => 'Nothing'])->assertUnprocessable();
        $this->keyed("/api/v1/customers/{$id}/adjustments", ['direction' => 'down', 'amount_paise' => -500, 'reason' => 'Negative'])->assertUnprocessable();
        $this->keyed("/api/v1/customers/{$id}/adjustments", ['direction' => 'up', 'amount_paise' => 1000000001, 'reason' => 'Too much'])->assertUnprocessable();
        $this->postJson("/api/v1/customers/{$id}/adjustments", ['direction' => 'down', 'amount_paise' => 500, 'reason' => 'No key'])->assertStatus(400);

        // Reversal reasons are checked the same way.
        $opening = CustomerLedgerEntry::where('customer_id', $id)->where('type', 'opening')->firstOrFail();
        $this->keyed("/api/v1/customers/{$id}/entries/{$opening->id}/reverse", [])->assertUnprocessable();
        $this->keyed("/api/v1/customers/{$id}/entries/{$opening->id}/reverse", ['reason' => '  '])->assertUnprocessable();

        // credit.reverse: cashier and pharmacist have it not.
        $this->actingAs($this->cashier);
        $this->keyed("/api/v1/customers/{$id}/adjustments", ['direction' => 'down', 'amount_paise' => 500, 'reason' => 'Settled'])->assertForbidden();
        $this->actingAs($this->pharmacist);
        $this->keyed("/api/v1/customers/{$id}/adjustments", ['direction' => 'down', 'amount_paise' => 500, 'reason' => 'Settled'])->assertForbidden();

        $this->assertSame(100000, Customer::find($id)->balance_paise);
        $this->assertSame(1, CustomerLedgerEntry::where('customer_id', $id)->count());

        $this->actingAs($this->owner);
        $this->keyed("/api/v1/customers/{$id}/adjustments", ['direction' => 'down', 'amount_paise' => 500, 'reason' => 'Rounded off at settlement'])->assertCreated()->assertJsonPath('balance_paise', 99500);
        $this->assertDatabaseHas('customer_ledger_entries', ['customer_id' => $id, 'type' => 'adjustment', 'credit_paise' => 500, 'note' => 'Rounded off at settlement']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'credit.adjusted', 'reason' => 'Rounded off at settlement']);
        $this->assertLedgersHealthy();
    }

    public function test_an_opening_balance_is_written_once_and_never_on_an_edit_or_a_repeated_request(): void
    {
        $this->actingAs($this->owner);
        $body = ['name' => 'Ramesh Patil', 'mobile' => '9800000010', 'opening_balance_paise' => 125000];

        // The same create sent twice (a double tap) makes one customer with one opening line.
        $first = $this->postJson('/api/v1/customers', $body, ['Idempotency-Key' => 'audit-open-1'])->assertCreated();
        $this->postJson('/api/v1/customers', $body, ['Idempotency-Key' => 'audit-open-1'])->assertCreated()->assertHeader('Idempotency-Replayed', 'true')->assertJsonPath('id', $first->json('id'));
        $id = $first->json('id');
        $this->assertSame(1, Customer::where('mobile', '9800000010')->count());
        $this->assertSame(1, CustomerLedgerEntry::where('customer_id', $id)->where('type', 'opening')->count());
        $this->assertSame(125000, Customer::find($id)->balance_paise);

        // An edit may not set, change or add an opening balance.
        $this->putJson("/api/v1/customers/{$id}", ['name' => 'Ramesh Patil', 'opening_balance_paise' => 125000])->assertUnprocessable();
        $this->putJson("/api/v1/customers/{$id}", ['name' => 'Ramesh Patil', 'opening_balance_paise' => 0])->assertUnprocessable();
        $this->putJson("/api/v1/customers/{$id}", ['name' => 'Ramesh Patil', 'balance_paise' => 0])->assertOk(); // unknown field is ignored, not applied
        $this->assertSame(125000, Customer::find($id)->balance_paise);
        $this->assertSame(1, CustomerLedgerEntry::where('customer_id', $id)->count());

        // A mistaken opening is fixed by a reversal, which then cannot run twice.
        $opening = CustomerLedgerEntry::where('customer_id', $id)->where('type', 'opening')->firstOrFail();
        $this->keyed("/api/v1/customers/{$id}/entries/{$opening->id}/reverse", ['reason' => 'Entered twice on paper'])->assertCreated()->assertJsonPath('balance_paise', 0);
        $this->keyed("/api/v1/customers/{$id}/entries/{$opening->id}/reverse", ['reason' => 'Entered twice on paper'])->assertStatus(409)->assertJsonPath('code', 'entry_already_reversed');
        $this->assertSame(0, Customer::find($id)->balance_paise);
        $this->assertSame(0, Payment::count(), 'reversing an opening balance moves no cash');
        $this->assertLedgersHealthy();
    }

    public function test_the_balance_always_equals_the_ledger_after_a_random_sequence_of_bills_payments_reversals_returns_and_cancels(): void
    {
        $this->actingAs($this->owner);
        $soap = $this->general('Dettol Soap', 5000, 1000);
        $id = $this->keyed('/api/v1/customers', ['name' => 'Ramesh Patil', 'opening_balance_paise' => 20000])->assertCreated()->json('id');
        $ramesh = Customer::findOrFail($id);
        $sales = [];
        $steps = [];

        mt_srand(20261225); // the same sequence every run, on every database
        for ($i = 0; $i < 60; $i++) {
            $op = mt_rand(1, 10);
            if ($op <= 3) {
                $qty = mt_rand(1, 4);
                $paid = mt_rand(0, 1) ? mt_rand(0, $qty) * 5000 : 0;
                $response = $this->sell([['product_id' => $soap->id, 'qty' => $qty]], ['customer_id' => $id] + ($paid > 0 ? $this->cash($paid) : []));
                $response->assertCreated();
                $sales[] = $response->json('id');
                $steps[] = "sale {$qty} x Rs 50, paid {$paid}";
            } elseif ($op <= 5) {
                $amount = mt_rand(1, 400) * 100;
                $this->pay($id, ['amount_paise' => $amount, 'method' => mt_rand(0, 1) ? 'cash' : 'upi'])->assertCreated();
                $steps[] = "payment {$amount}";
            } elseif ($op === 6) {
                $reversed = CustomerLedgerEntry::where('customer_id', $id)->whereNotNull('reverses_id')->pluck('reverses_id');
                $entry = CustomerLedgerEntry::where('customer_id', $id)->whereIn('type', ['payment', 'adjustment'])->whereNotIn('id', $reversed)->orderByDesc('id')->first();
                if ($entry !== null) {
                    $this->keyed("/api/v1/customers/{$id}/entries/{$entry->id}/reverse", ['reason' => 'Audit reversal'])->assertCreated();
                    $steps[] = "reverse {$entry->type} {$entry->debit_paise}/{$entry->credit_paise}";
                }
            } elseif ($op <= 8) {
                $open = Sale::whereIn('id', $sales)->where('status', 'completed')->get()->filter(fn (Sale $s) => $s->items()->first()->returned_qty_base < $s->items()->first()->qty_base);
                if ($open->isNotEmpty()) {
                    $sale = $open->first();
                    $mode = mt_rand(0, 1) ? 'account_credit' : 'refund';
                    $this->return($sale, [['line_no' => 1, 'qty' => 1, 'bucket' => 'sellable']], ['refund_mode' => $mode, 'refund_method' => 'cash'])->assertCreated();
                    $steps[] = "return 1 of bill {$sale->invoice_no} as {$mode}";
                }
            } elseif ($op === 9) {
                $fresh = Sale::whereIn('id', $sales)->where('status', 'completed')->get()->first(fn (Sale $s) => SaleReturn::where('sale_id', $s->id)->doesntExist());
                if ($fresh !== null) {
                    $this->cancel($fresh, 'Audit cancel')->assertOk();
                    $steps[] = "cancel bill {$fresh->invoice_no}";
                }
            } else {
                $direction = mt_rand(0, 1) ? 'up' : 'down';
                $amount = mt_rand(1, 50) * 100;
                $this->keyed("/api/v1/customers/{$id}/adjustments", ['direction' => $direction, 'amount_paise' => $amount, 'reason' => 'Audit adjustment'])->assertCreated();
                $steps[] = "adjust {$direction} {$amount}";
            }

            $balance = $ramesh->refresh()->balance_paise;
            $trail = implode(' | ', array_slice($steps, -4));
            $this->assertSame($this->ledgerTotal($id), $balance, "balance drifted from the ledger after step {$i}: {$trail}");
            $last = CustomerLedgerEntry::where('customer_id', $id)->orderByDesc('id')->first();
            $this->assertSame($balance, $last->balance_after_paise, "the last statement line disagrees with the card after step {$i}: {$trail}");
            $this->assertSame($balance, $this->getJson("/api/v1/customers/{$id}")->assertOk()->json('balance_paise'));
        }

        $this->assertGreaterThan(10, count($steps));
        $this->assertGreaterThan(0, SaleReturn::count());
        $this->assertGreaterThan(0, CustomerLedgerEntry::where('customer_id', $id)->where('type', 'reversal')->count());
        // S7.2: an udhar bill posts its whole total as the 'sale' line and the money taken on it as a 'payment' line;
        // a cancel reverses exactly the udhar part. Fully paid bills touch the statement not at all.
        $udharBills = Sale::whereIn('id', $sales)->where('credit_paise', '>', 0);
        $this->assertSame((int) (clone $udharBills)->sum('total_paise'), (int) CustomerLedgerEntry::where('customer_id', $id)->where('type', 'sale')->sum('debit_paise'));
        $this->assertSame((int) (clone $udharBills)->sum('paid_paise'), (int) CustomerLedgerEntry::where('customer_id', $id)->where('type', 'payment')->where('source_type', (new Sale)->getMorphClass())->sum('credit_paise'));
        $this->assertSame((int) (clone $udharBills)->where('status', 'cancelled')->sum('credit_paise'),
            (int) CustomerLedgerEntry::where('customer_id', $id)->where('type', 'reversal')->where('source_type', (new Sale)->getMorphClass())->sum('credit_paise'));
        $this->assertLedgersHealthy();
    }

    // ---- udhar: visibility and billing rules ----------------------------------------------------

    public function test_a_customer_of_another_store_is_invisible_to_every_customer_endpoint(): void
    {
        $other = Store::create(['name' => 'Other Shop']);
        $foreign = $this->customer(['name' => 'Vitthal Shinde', 'mobile' => '9700000099'], $other->id);
        DB::transaction(fn () => app(CustomerLedger::class)->post($foreign, 'opening', 7000, 0, null, $this->owner->id, 'Opening balance'));
        $entry = CustomerLedgerEntry::where('customer_id', $foreign->id)->firstOrFail();
        $mine = $this->customer(['name' => 'Ramesh Patil']);

        $this->actingAs($this->owner);
        $list = $this->getJson('/api/v1/customers?search=vitthal')->assertOk();
        $this->assertSame([], $list->json('data'));
        $this->assertNotContains($foreign->id, array_column($this->getJson('/api/v1/customers')->json('data'), 'id'));
        $this->getJson('/api/v1/customers?owing=1')->assertOk()->assertJsonPath('total_owed_paise', 0)->assertJsonPath('customers_owing', 0);
        $this->getJson("/api/v1/customers/{$foreign->id}")->assertNotFound();
        $this->putJson("/api/v1/customers/{$foreign->id}", ['name' => 'Taken over'])->assertNotFound();
        $this->pay($foreign->id, ['amount_paise' => 100])->assertNotFound();
        $this->keyed("/api/v1/customers/{$foreign->id}/adjustments", ['direction' => 'down', 'amount_paise' => 100, 'reason' => 'Not mine'])->assertNotFound();
        $this->keyed("/api/v1/customers/{$foreign->id}/entries/{$entry->id}/reverse", ['reason' => 'Not mine'])->assertNotFound();
        // A foreign entry id under one of my customers is not found either.
        $this->keyed("/api/v1/customers/{$mine->id}/entries/{$entry->id}/reverse", ['reason' => 'Cross-wired'])->assertNotFound();
        // And a bill for my shop cannot be put on a foreign account.
        $this->assertContains($this->sell([['product_id' => $this->general()->id, 'qty' => 1]], ['customer_id' => $foreign->id])->status(), [404, 409, 422]);

        $this->assertSame(7000, $foreign->refresh()->balance_paise);
        $this->assertSame('Vitthal Shinde', $foreign->name);
        $this->assertSame(1, CustomerLedgerEntry::where('customer_id', $foreign->id)->count());
        $this->assertSame(0, Sale::count());
    }

    public function test_an_inactive_customer_cannot_be_billed_and_leaves_the_list_but_keeps_the_balance(): void
    {
        $soap = $this->general();
        $ramesh = $this->customer();
        $this->bill([['product_id' => $soap->id, 'qty' => 2]], ['customer_id' => $ramesh->id]); // owes Rs 100
        $ramesh->update(['is_active' => false]);

        $response = $this->sell([['product_id' => $soap->id, 'qty' => 1]], ['customer_id' => $ramesh->id]);
        $this->assertContains($response->status(), [404, 409, 422], $response->getContent());
        $response = $this->sell([['product_id' => $soap->id, 'qty' => 1]], ['customer_id' => $ramesh->id] + $this->cash(5000)); // even a fully paid bill
        $this->assertContains($response->status(), [404, 409, 422], $response->getContent());

        $this->assertSame(1, Sale::count());
        $this->assertSame(18, $this->sellable($soap));
        $this->assertSame(10000, $ramesh->refresh()->balance_paise);
        $this->assertNotContains($ramesh->id, array_column($this->getJson('/api/v1/customers')->assertOk()->json('data'), 'id'));
        $this->assertNotContains($ramesh->id, array_column($this->getJson('/api/v1/customers?owing=1')->assertOk()->json('data'), 'id'));
        $this->assertLedgersHealthy();
    }

    public function test_the_udhar_limit_can_be_waved_through_only_by_someone_with_the_override_permission(): void
    {
        $soap = $this->general();
        $limited = $this->customer(['credit_limit_paise' => 15000]);
        $line = [['product_id' => $soap->id, 'qty' => 2]]; // Rs 100

        $this->sell($line, ['customer_id' => $limited->id])->assertCreated(); // Rs 100 owed, under the Rs 150 limit
        $this->sell($line, ['customer_id' => $limited->id])->assertStatus(409)->assertJsonPath('code', 'credit_limit_exceeded')->assertJsonPath('limit_paise', 15000)->assertJsonPath('balance_paise', 10000);
        $this->sell($line, ['customer_id' => $limited->id, 'override_credit_limit' => true])->assertStatus(409)->assertJsonPath('code', 'credit_limit_exceeded');
        $this->actingAs($this->pharmacist);
        $this->sell($line, ['customer_id' => $limited->id, 'override_credit_limit' => true])->assertStatus(409)->assertJsonPath('code', 'credit_limit_exceeded');
        // Paying part so the udhar stays within the limit is fine for anyone: Rs 100 owed + Rs 50 = Rs 150.
        $this->actingAs($this->cashier);
        $this->sell($line, ['customer_id' => $limited->id] + $this->cash(5000))->assertCreated();
        $this->sell($line, ['customer_id' => $limited->id] + $this->cash(9900))->assertStatus(409)->assertJsonPath('code', 'credit_limit_exceeded'); // Rs 1 over

        $this->assertSame(15000, $limited->refresh()->balance_paise);
        $this->assertSame(2, Sale::count());
        $this->assertSame(16, $this->sellable($soap), 'refused bills must take no stock');

        // The cashier cannot raise the limit to get round it either.
        $this->putJson("/api/v1/customers/{$limited->id}", ['name' => 'Ramesh Patil', 'credit_limit_paise' => 1000000])->assertOk()->assertJsonPath('credit_limit_paise', 15000);
        $this->assertSame(15000, $limited->refresh()->credit_limit_paise);

        $this->actingAs($this->owner);
        $this->sell($line, ['customer_id' => $limited->id, 'override_credit_limit' => true])->assertCreated();
        $this->assertDatabaseHas('audit_logs', ['action' => 'sales.credit_limit_overridden']);
        $this->assertSame(25000, $limited->refresh()->balance_paise);
        $this->assertLedgersHealthy();
    }

    public function test_the_overdue_flag_turns_on_only_after_the_configured_number_of_days_without_a_payment(): void
    {
        $this->actingAs($this->owner);
        $this->owner->store->putSetting('udhar_overdue_days', 10);
        $this->owner->unsetRelation('store');

        Carbon::setTestNow(Carbon::parse('2026-12-01 10:00', 'Asia/Kolkata'));
        $id = $this->keyed('/api/v1/customers', ['name' => 'Old Debt', 'opening_balance_paise' => 50000])->assertCreated()->json('id');
        $paidUp = $this->keyed('/api/v1/customers', ['name' => 'Paid Up', 'opening_balance_paise' => 50000])->assertCreated()->json('id');
        $this->pay($paidUp, ['amount_paise' => 50000])->assertCreated()->assertJsonPath('balance_paise', 0);

        $flag = fn (int $customer) => $this->getJson("/api/v1/customers/{$customer}")->assertOk()->json();

        Carbon::setTestNow(Carbon::parse('2026-12-11 10:00', 'Asia/Kolkata')); // day 10: not yet
        $this->assertSame(10, $flag($id)['days_since_payment']);
        $this->assertFalse($flag($id)['overdue']);
        Carbon::setTestNow(Carbon::parse('2026-12-12 10:00', 'Asia/Kolkata')); // day 11: overdue
        $this->assertSame(11, $flag($id)['days_since_payment']);
        $this->assertTrue($flag($id)['overdue']);
        $this->assertFalse($flag($paidUp)['overdue'], 'nothing owed, nothing overdue');
        $rows = collect($this->getJson('/api/v1/customers?owing=1')->assertOk()->json('data'))->keyBy('id');
        $this->assertTrue($rows[$id]['overdue']);
        $this->assertArrayNotHasKey($paidUp, $rows->all());

        // A payment resets the clock; a reversed payment does not count as "paid".
        $this->pay($id, ['amount_paise' => 100])->assertCreated();
        $this->assertFalse($flag($id)['overdue']);
        $this->assertSame(0, $flag($id)['days_since_payment']);
        $payment = CustomerLedgerEntry::where('customer_id', $id)->where('type', 'payment')->firstOrFail();
        $this->keyed("/api/v1/customers/{$id}/entries/{$payment->id}/reverse", ['reason' => 'Wrong customer'])->assertCreated();
        $this->assertTrue($flag($id)['overdue'], 'a reversed payment must not hide an overdue account');
        $this->assertSame(11, $flag($id)['days_since_payment']);

        // A longer limit set by the shop applies at once.
        $this->owner->store->putSetting('udhar_overdue_days', 60);
        $this->owner->unsetRelation('store');
        $this->assertFalse($flag($id)['overdue']);
    }

    public function test_the_statement_lists_newest_first_capped_and_the_customer_list_is_paginated(): void
    {
        $this->actingAs($this->owner);
        $id = $this->keyed('/api/v1/customers', ['name' => 'Ramesh Patil', 'opening_balance_paise' => 10000])->assertCreated()->json('id');
        Carbon::setTestNow(Carbon::parse('2026-12-02 10:00', 'Asia/Kolkata'));
        $this->pay($id, ['amount_paise' => 3000])->assertCreated();
        Carbon::setTestNow(Carbon::parse('2026-12-03 10:00', 'Asia/Kolkata'));
        $this->keyed("/api/v1/customers/{$id}/adjustments", ['direction' => 'up', 'amount_paise' => 500, 'reason' => 'Missed line'])->assertCreated();

        $entries = $this->getJson("/api/v1/customers/{$id}")->assertOk()->json('entries');
        $this->assertSame(['adjustment', 'payment', 'opening'], array_column($entries, 'type'));
        $this->assertSame(['2026-12-03', '2026-12-02', '2026-12-01'], array_column($entries, 'date'));
        $this->assertSame([7500, 7000, 10000], array_column($entries, 'balance_after_paise'));
        $this->assertSame(7500, Customer::find($id)->balance_paise);

        // The statement is capped at 200 lines, newest first, so an old account still opens quickly.
        $customer = Customer::findOrFail($id);
        DB::transaction(function () use ($customer) {
            for ($i = 1; $i <= 205; $i++) {
                app(CustomerLedger::class)->post($customer, 'adjustment', 1, 0, null, $this->owner->id, "line {$i}");
            }
        });
        $entries = $this->getJson("/api/v1/customers/{$id}")->assertOk()->json('entries');
        $this->assertCount(200, $entries);
        $this->assertSame('line 205', $entries[0]['note']);
        $this->assertSame('line 6', $entries[199]['note']);
        $this->assertSame(Customer::find($id)->balance_paise, $entries[0]['balance_after_paise']);
        $this->assertLedgersHealthy();

        // The customer list comes in pages of 25, by name.
        for ($i = 1; $i <= 30; $i++) {
            $this->customer(['name' => sprintf('Customer %02d', $i), 'mobile' => sprintf('97000000%02d', $i)]);
        }
        $page1 = $this->getJson('/api/v1/customers')->assertOk()->assertJsonCount(25, 'data')->assertJsonPath('meta.total', 31)->assertJsonPath('meta.last_page', 2)->assertJsonPath('meta.page', 1);
        $names = array_column($page1->json('data'), 'name');
        $sorted = $names;
        sort($sorted, SORT_STRING);
        $this->assertSame($sorted, $names);
        $this->getJson('/api/v1/customers?page=2')->assertOk()->assertJsonCount(6, 'data')->assertJsonPath('meta.page', 2);
        $this->getJson('/api/v1/customers?search=customer+07')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Customer 07');
    }

    // ---- immutability -----------------------------------------------------------------------------

    public function test_credit_notes_their_lines_and_ledger_entries_refuse_every_update_and_delete_at_the_model_level(): void
    {
        $soap = $this->general();
        $ramesh = $this->customer();
        $sale = $this->bill([['product_id' => $soap->id, 'qty' => 2]], ['customer_id' => $ramesh->id]);
        $this->return($sale, [['line_no' => 1, 'qty' => 1, 'bucket' => 'sellable']], ['refund_mode' => 'account_credit'])->assertCreated();
        $note = SaleReturn::firstOrFail();
        $line = SaleReturnItem::firstOrFail();
        $entry = CustomerLedgerEntry::where('type', 'return')->firstOrFail();

        $this->assertThrows(fn () => $note->update(['total_paise' => 1]), LogicException::class);
        $this->assertThrows(fn () => $note->update(['refund_mode' => 'refund']), LogicException::class);
        $this->assertThrows(fn () => $note->update(['customer_id' => null]), LogicException::class);
        $this->assertThrows(fn () => $note->forceFill(['reason' => 'edited'])->save(), LogicException::class);
        $this->assertThrows(fn () => $note->delete(), LogicException::class);
        $this->assertThrows(fn () => $line->update(['qty_base' => 99]), LogicException::class);
        $this->assertThrows(fn () => $line->update(['bucket' => 'unsellable']), LogicException::class);
        $this->assertThrows(fn () => $line->delete(), LogicException::class);
        $this->assertThrows(fn () => $entry->update(['credit_paise' => 1]), LogicException::class);
        $this->assertThrows(fn () => $entry->update(['balance_after_paise' => 0]), LogicException::class);
        $this->assertThrows(fn () => $entry->delete(), LogicException::class);
        $this->assertThrows(fn () => SaleReturn::whereKey($note->id)->firstOrFail()->update(['total_paise' => 1]), LogicException::class);

        $this->assertSame(5000, $note->refresh()->total_paise);
        $this->assertSame('account_credit', $note->refund_mode);
        $this->assertSame('Did not need it', $note->reason);
        $this->assertSame(['sellable', 1], [$line->refresh()->bucket, $line->qty_base]);
        $this->assertSame(5000, $entry->refresh()->credit_paise);
        $this->assertSame(1, SaleReturn::count());
        $this->assertSame(1, SaleReturnItem::count());
        $this->assertSame(5000, $ramesh->refresh()->balance_paise);
        $this->assertLedgersHealthy();
    }
}
