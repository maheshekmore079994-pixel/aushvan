<?php

namespace Tests\Feature;

use App\Actions\AddOpeningStock;
use App\Actions\SaveProduct;
use App\Domain\Inventory\StockLedger;
use App\Enums\GstMode;
use App\Enums\RoleName;
use App\Models\Customer;
use App\Models\Doctor;
use App\Models\DrugSchedule;
use App\Models\HeldBill;
use App\Models\InventoryMovement;
use App\Models\Payment;
use App\Models\Prescription;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockBatch;
use App\Models\Store;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Release audit (December 2026): attempts to break the sale (POS) backend.
 *
 * Every test here tries to make the server do something a counter must never be able to do:
 * sell what is not there, sell expired or foreign stock, change a price or a total from the
 * browser, take udhar without a customer, skip a prescription, make two bills from one cart.
 * A test that fails because of an application bug carries a "// BUG:" comment.
 */
class AuditPosTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $cashier;

    protected function setUp(): void
    {
        parent::setUp();
        // Stock is added in November so that a batch expiring in November can be made and then be
        // out of date once a test moves the clock to December.
        Carbon::setTestNow(Carbon::parse('2026-11-15 10:00', 'Asia/Kolkata'));
        $this->owner = $this->userWithRole(RoleName::Owner);
        $this->cashier = $this->userWithRole(RoleName::Cashier);
        $this->owner->store->update(['gst_mode' => GstMode::Regular, 'gstin' => '27AAAAA0000A1Z5']);
        $this->actingAs($this->cashier);
    }

    // ---- Helpers ----------------------------------------------------------------------------

    private function unit(string $code): int
    {
        return Unit::where('code', $code)->value('id');
    }

    private function tax(string $name): int
    {
        return TaxRate::where('name', $name)->value('id');
    }

    /** The owner of a second, unrelated shop. */
    private function otherShopOwner(): User
    {
        $store = Store::create(['name' => 'Other Kirana Stores']);
        $user = User::factory()->create(['store_id' => $store->id, 'name' => 'Other Owner']);
        $user->assignRole(RoleName::Owner->value);

        return $user->refresh();
    }

    /** A strip-of-10 medicine at Rs 30 a strip (cost Rs 23.40) with batches [batch no, expiry month, strips]. */
    private function medicine(string $name, string $schedule = 'NONE', array $batches = [['B1', '2028-05', 10]], ?User $as = null): Product
    {
        $as ??= $this->owner;
        $product = app(SaveProduct::class)->handle($as, [
            'type' => 'medical', 'name' => $name, 'hsn_code' => '3004', 'tax_rate_id' => $this->tax('GST 5%'),
            'base_unit_id' => $this->unit('TAB'), 'pack_unit_id' => $this->unit('STRIP'), 'pack_size' => 10,
            'allow_loose_sale' => true, 'mrp_paise' => 3000, 'selling_price_paise' => 3000,
            'medicine' => ['generic_name' => 'Paracetamol', 'drug_schedule_id' => DrugSchedule::where('code', $schedule)->value('id')],
        ]);
        foreach ($batches as [$batchNo, $expiry, $strips]) {
            app(AddOpeningStock::class)->handle($as, $product, [['qty' => $strips, 'cost_paise' => 2340, 'batch_no' => $batchNo,
                'expiry_date' => Carbon::createFromFormat('!Y-m', $expiry)->endOfMonth()->toDateString()]]);
        }

        return $product;
    }

    /** A piece-sold general item at the given price (cost 90 % of it). */
    private function general(string $name, int $pricePaise = 5000, int $stock = 20, ?User $as = null, string $taxRate = 'GST 5%'): Product
    {
        $as ??= $this->owner;
        $product = app(SaveProduct::class)->handle($as, [
            'type' => 'general', 'name' => $name, 'tax_rate_id' => $this->tax($taxRate),
            'base_unit_id' => $this->unit('PCS'), 'mrp_paise' => $pricePaise, 'selling_price_paise' => $pricePaise,
        ]);
        if ($stock > 0) {
            app(AddOpeningStock::class)->handle($as, $product, [['qty' => $stock, 'cost_paise' => (int) ($pricePaise * 0.9)]]);
        }

        return $product;
    }

    private function customer(?User $as = null, array $attributes = []): Customer
    {
        return Customer::create($attributes + [
            'ulid' => (string) Str::ulid(), 'store_id' => ($as ?? $this->owner)->store_id, 'name' => 'Ramesh Patil',
            'mobile' => '9800000010', 'search_text' => 'ramesh patil 9800000010',
        ])->refresh();
    }

    private function sell(array $lines, array $extra = []): TestResponse
    {
        return $this->postJson('/api/v1/sales', $extra + ['ulid' => (string) Str::ulid(), 'lines' => $lines, 'payments' => []]);
    }

    private function preview(array $lines): TestResponse
    {
        return $this->postJson('/api/v1/sales/preview', ['lines' => $lines]);
    }

    private function cash(int $paise): array
    {
        return ['payments' => [['method' => 'cash', 'amount_paise' => $paise]]];
    }

    private function sellable(Product $product): int
    {
        return (int) StockBatch::where('product_id', $product->id)->sum('qty_sellable');
    }

    /** Nothing was sold, paid or moved. */
    private function assertNothingHappened(): void
    {
        $this->assertSame(0, Sale::count());
        $this->assertSame(0, Payment::count());
        $this->assertSame(0, InventoryMovement::where('type', 'sale')->count());
        $this->assertSame([], app(StockLedger::class)->findMismatches());
    }

    // ---- Quantities and stock ---------------------------------------------------------------

    public function test_zero_negative_fractional_and_oversized_quantities_are_refused_by_validation(): void
    {
        $crocin = $this->medicine('Crocin 500 Tablet');

        foreach ([0, -1, 1.5, 'two', null, 10000001] as $qty) {
            $this->sell([['product_id' => $crocin->id, 'qty' => $qty]], $this->cash(3000))->assertStatus(422);
            $this->preview([['product_id' => $crocin->id, 'qty' => $qty]])->assertStatus(422);
        }
        // Validation is the only gate for 201 lines too: the cart is refused before any pricing.
        $this->sell(array_fill(0, 201, ['product_id' => $crocin->id, 'qty' => 1]), $this->cash(3000))->assertStatus(422);

        $this->assertSame(100, $this->sellable($crocin));
        $this->assertNothingHappened();
    }

    public function test_more_than_the_stock_is_refused_and_no_setting_lets_stock_go_negative(): void
    {
        $crocin = $this->medicine('Crocin 500 Tablet'); // 10 strips

        $this->sell([['product_id' => $crocin->id, 'qty' => 11]], $this->cash(33000))
            ->assertStatus(409)->assertJsonPath('code', 'insufficient_stock')
            ->assertJsonPath('line_errors.0.available', 10)->assertJsonPath('line_errors.0.unit', 'STRIP');

        // DATABASE_DESIGN.md (D-019): the negative-stock setting is not implemented, so negative stock is
        // always refused. A setting row with any such name must not open the door.
        foreach (['allow_negative_stock', 'negative_stock', 'allow_negative'] as $key) {
            $this->owner->store->putSetting($key, true);
        }
        $this->cashier->unsetRelation('store');
        $this->sell([['product_id' => $crocin->id, 'qty' => 11]], $this->cash(33000))->assertStatus(409)->assertJsonPath('code', 'insufficient_stock');

        // Two lines of the same product add up: 6 + 6 strips from 10 is refused on the second line.
        $this->sell([['product_id' => $crocin->id, 'qty' => 6], ['product_id' => $crocin->id, 'qty' => 6]], $this->cash(36000))
            ->assertStatus(409)->assertJsonPath('code', 'insufficient_stock')
            ->assertJsonPath('line_errors.0.index', 1)->assertJsonPath('line_errors.0.available', 4);

        $this->assertSame(100, $this->sellable($crocin));
        $this->assertNothingHappened();
    }

    public function test_loose_quantity_beyond_what_the_batches_hold_is_refused_and_loose_tablets_may_cross_batches(): void
    {
        $crocin = $this->medicine('Crocin 500 Tablet', batches: [['A', '2027-06', 1], ['B', '2028-05', 1]]); // 20 tablets

        $this->sell([['product_id' => $crocin->id, 'unit' => 'base', 'qty' => 25]], $this->cash(7500))
            ->assertStatus(409)->assertJsonPath('code', 'insufficient_stock')
            ->assertJsonPath('line_errors.0.available', 20)->assertJsonPath('line_errors.0.unit', 'TAB');
        $this->assertSame(20, $this->sellable($crocin));

        // 15 loose tablets: 10 from A (expires first), 5 from B; priced at 3.00 each = Rs 45.
        $bill = $this->sell([['product_id' => $crocin->id, 'unit' => 'base', 'qty' => 15]], $this->cash(4500))->assertCreated()
            ->assertJsonPath('totals.total_paise', 4500)->assertJsonCount(2, 'items');
        $this->assertSame([['A', 10], ['B', 5]], array_map(fn ($i) => [$i['batch_no'], $i['qty']], $bill->json('items')));
        $this->assertSame(5, $this->sellable($crocin));
        $this->assertSame([], app(StockLedger::class)->findMismatches());
    }

    public function test_an_expired_batch_cannot_be_sold_by_id_nor_picked_by_fefo_nor_offered_by_search(): void
    {
        $crocin = $this->medicine('Crocin 500 Tablet', batches: [['OLD', '2026-11', 5], ['NEW', '2028-05', 2]]);
        $old = StockBatch::where('batch_no', 'OLD')->sole();
        Carbon::setTestNow(Carbon::parse('2026-12-25 10:00', 'Asia/Kolkata')); // OLD has now expired

        $this->sell([['product_id' => $crocin->id, 'qty' => 1, 'batch_id' => $old->id]], $this->cash(3000))
            ->assertStatus(409)->assertJsonPath('code', 'batch_expired')->assertJsonPath('line_errors.0.batch_no', 'OLD');

        // FEFO would pick OLD (earliest expiry) if expiry were ignored: it must skip to NEW and run out at 2.
        $this->sell([['product_id' => $crocin->id, 'qty' => 3]], $this->cash(9000))
            ->assertStatus(409)->assertJsonPath('code', 'insufficient_stock')->assertJsonPath('line_errors.0.available', 2);
        $this->preview([['product_id' => $crocin->id, 'qty' => 1, 'batch_id' => $old->id]])->assertOk()->assertJsonPath('errors.0.code', 'batch_expired');

        $search = $this->getJson('/api/v1/pos/search?q=crocin')->assertOk();
        $this->assertSame(['NEW'], array_column($search->json('data.0.batches'), 'batch_no'));
        $search->assertJsonPath('data.0.stock_qty', 20)->assertJsonPath('data.0.expired_qty', 50);

        // Loose tablets from the expired batch are refused too.
        $this->sell([['product_id' => $crocin->id, 'unit' => 'base', 'qty' => 1, 'batch_id' => $old->id]], $this->cash(300))->assertStatus(409);

        $this->assertSame(50, $old->refresh()->qty_sellable);
        $this->assertNothingHappened();
    }

    // ---- Things that belong to someone else -------------------------------------------------

    public function test_a_product_or_batch_of_another_shop_cannot_be_sold(): void
    {
        $other = $this->otherShopOwner();
        $theirs = $this->general('Their Soap', as: $other);
        $theirBatch = StockBatch::where('product_id', $theirs->id)->sole();
        $mine = $this->general('My Soap');

        $this->sell([['product_id' => $theirs->id, 'qty' => 1]], $this->cash(5000))
            ->assertStatus(409)->assertJsonPath('code', 'product_unavailable');
        $this->preview([['product_id' => $theirs->id, 'qty' => 1]])->assertOk()->assertJsonPath('errors.0.code', 'product_unavailable');
        // My product with their batch id: not sold from their batch, not sold at all.
        $this->sell([['product_id' => $mine->id, 'qty' => 1, 'batch_id' => $theirBatch->id]], $this->cash(5000))->assertStatus(409);

        $this->assertSame(20, $theirBatch->refresh()->qty_sellable);
        $this->assertSame(20, $this->sellable($mine));
        $this->assertNothingHappened();
    }

    public function test_a_batch_of_another_product_in_the_same_shop_is_never_used_for_a_line(): void
    {
        $crocin = $this->medicine('Crocin 500 Tablet');
        $soap = $this->general('Dettol Soap');
        $soapBatch = StockBatch::where('product_id', $soap->id)->sole();

        $this->sell([['product_id' => $crocin->id, 'qty' => 1, 'batch_id' => $soapBatch->id]], $this->cash(3000))
            ->assertStatus(409)->assertJsonPath('code', 'insufficient_stock');
        $this->sell([['product_id' => $crocin->id, 'qty' => 1, 'batch_id' => 999999]], $this->cash(3000))->assertStatus(409);

        $this->assertSame(20, $soapBatch->refresh()->qty_sellable);
        $this->assertSame(100, $this->sellable($crocin));
        $this->assertNothingHappened();
    }

    public function test_an_inactive_or_deleted_product_cannot_be_sold_or_found(): void
    {
        $soap = $this->general('Dettol Soap');
        $rice = $this->general('Rice 1kg', 9000);
        $soap->update(['is_active' => false]);
        $rice->delete();

        foreach ([$soap, $rice] as $product) {
            $this->sell([['product_id' => $product->id, 'qty' => 1]], $this->cash(5000))
                ->assertStatus(409)->assertJsonPath('code', 'product_unavailable');
            $this->assertSame(20, $this->sellable($product));
        }
        $this->getJson('/api/v1/pos/search?q=dettol')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/pos/search?q=rice')->assertOk()->assertJsonCount(0, 'data');
        $this->assertNothingHappened();
    }

    public function test_a_customer_of_another_shop_or_an_inactive_customer_cannot_be_put_on_a_bill(): void
    {
        $soap = $this->general('Dettol Soap');
        $other = $this->otherShopOwner();
        $theirCustomer = $this->customer($other, ['name' => 'Their Customer']);
        $gone = $this->customer(attributes: ['name' => 'Gone', 'is_active' => false, 'mobile' => '9800000011']);

        foreach ([$theirCustomer, $gone] as $customer) {
            $response = $this->sell([['product_id' => $soap->id, 'qty' => 1]], ['customer_id' => $customer->id]);
            $this->assertContains($response->status(), [404, 409, 422], 'a foreign or inactive customer must be refused');
            $this->assertNotSame('Their Customer', $response->json('customer.name'));
            $this->assertSame(0, $customer->refresh()->balance_paise);
        }
        // Fully paid with such a customer must be refused as well: the bill would carry their name.
        $this->sell([['product_id' => $soap->id, 'qty' => 1]], ['customer_id' => $theirCustomer->id] + $this->cash(5000))->assertStatus(409)->assertJsonPath('code', 'customer_unavailable');

        $this->assertSame(20, $this->sellable($soap));
        $this->assertNothingHappened();
    }

    public function test_a_bill_of_another_shop_cannot_be_viewed(): void
    {
        $other = $this->otherShopOwner();
        $theirs = $this->general('Their Soap', as: $other);
        $id = $this->actingAs($other)->sell([['product_id' => $theirs->id, 'qty' => 1]], $this->cash(5000))->assertCreated()->json('id');

        $this->actingAs($this->cashier)->getJson("/api/v1/sales/{$id}")->assertNotFound();
        $this->getJson('/api/v1/sales')->assertOk()->assertJsonPath('meta.total', 0);
    }

    // ---- Prices, discounts and totals -------------------------------------------------------

    public function test_a_cashier_cannot_type_a_price_above_mrp_or_below_cost_without_the_permission(): void
    {
        $crocin = $this->medicine('Crocin 500 Tablet'); // MRP 30.00, cost 23.40

        foreach ([3001, 1000, 1] as $price) {
            $this->preview([['product_id' => $crocin->id, 'qty' => 1, 'price_paise' => $price]])
                ->assertStatus(409)->assertJsonPath('code', 'price_override_not_allowed');
            $this->sell([['product_id' => $crocin->id, 'qty' => 1, 'price_paise' => $price]], $this->cash($price))
                ->assertStatus(409)->assertJsonPath('code', 'price_override_not_allowed');
        }
        // Even the ordinary price typed explicitly needs the permission (the permission is about typing, not the amount).
        $this->sell([['product_id' => $crocin->id, 'qty' => 1, 'price_paise' => 3000]], $this->cash(3000))->assertStatus(409);

        $this->assertSame(100, $this->sellable($crocin));
        $this->assertNothingHappened();
    }

    public function test_with_the_price_permission_a_price_above_mrp_is_still_refused_on_the_bill_itself(): void
    {
        $this->cashier->givePermissionTo('sales.price_override');
        $crocin = $this->medicine('Crocin 500 Tablet');

        // The preview reports the problem as a line error; the bill must refuse, not just warn.
        $this->preview([['product_id' => $crocin->id, 'qty' => 1, 'price_paise' => 3001]])->assertOk()->assertJsonPath('errors.0.code', 'price_above_mrp');
        $this->sell([['product_id' => $crocin->id, 'qty' => 1, 'price_paise' => 3001]], $this->cash(3001))
            ->assertStatus(409)->assertJsonPath('code', 'price_above_mrp')->assertJsonPath('line_errors.0.mrp_paise', 3000);
        $this->assertNothingHappened();

        // Below cost is allowed with the permission (a loss-making sale is the owner's call); the bill still
        // records the true cost so the profit report shows the loss.
        $this->sell([['product_id' => $crocin->id, 'qty' => 1, 'price_paise' => 1000]], $this->cash(1000))
            ->assertCreated()->assertJsonPath('totals.total_paise', 1000)->assertJsonPath('items.0.pack_price_paise', 1000)
            ->assertJsonPath('items.0.mrp_paise', 3000)->assertJsonMissingPath('items.0.cost_paise');
        $this->assertSame(2340, Sale::sole()->cost_paise);
        $this->assertSame(3000, $crocin->fresh()->selling_price_paise);
    }

    public function test_discounts_over_the_limit_negative_or_over_a_hundred_percent_are_refused(): void
    {
        $soap = $this->general('Dettol Soap');
        $line = fn ($discount) => [['product_id' => $soap->id, 'qty' => 2, 'discount_percent' => $discount]];

        // No limit set: any discount is refused.
        $this->sell($line(1), $this->cash(9900))->assertStatus(409)->assertJsonPath('code', 'discount_not_allowed');

        $this->owner->store->putSetting('max_discount_percent', 5);
        $this->cashier->unsetRelation('store');
        $this->sell($line(5.01), $this->cash(9499))->assertStatus(409)->assertJsonPath('code', 'discount_over_limit')->assertJsonPath('limit_percent', 5);
        $this->sell($line(-5), $this->cash(10500))->assertStatus(422);      // a negative discount would raise the price
        $this->sell($line(100.5), $this->cash(1))->assertStatus(422);
        $this->sell($line('5%'), $this->cash(9500))->assertStatus(422);
        $this->assertNothingHappened();

        $this->sell($line(5), $this->cash(9500))->assertCreated()->assertJsonPath('totals.discount_paise', 500)->assertJsonPath('totals.total_paise', 9500);
    }

    public function test_a_discount_with_stray_whitespace_is_refused_cleanly_not_with_a_server_error(): void
    {
        $this->owner->store->putSetting('max_discount_percent', 10);
        $this->cashier->unsetRelation('store');
        $soap = $this->general('Dettol Soap');

        // PHP's is_numeric (Laravel "numeric") accepts surrounding whitespace; the money maths must not crash on it.
        foreach ([' 5', '5 ', ' 5 ', "5\n"] as $discount) {
            $status = $this->preview([['product_id' => $soap->id, 'qty' => 2, 'discount_percent' => $discount]])->status();
            $this->assertContains($status, [200, 409, 422], "discount '".addcslashes($discount, "\n")."' answered {$status}");
            $status = $this->sell([['product_id' => $soap->id, 'qty' => 2, 'discount_percent' => $discount]], $this->cash(9500))->status();
            $this->assertContains($status, [201, 409, 422], "discount '".addcslashes($discount, "\n")."' answered {$status}");
        }
        $this->assertSame([], app(StockLedger::class)->findMismatches());
    }

    public function test_totals_prices_and_costs_sent_by_the_browser_are_ignored(): void
    {
        $crocin = $this->medicine('Crocin 500 Tablet');

        $bill = $this->sell([[
            'product_id' => $crocin->id, 'qty' => 2,
            // Nothing below may change the bill: the server prices the cart itself.
            'line_total_paise' => 1, 'gross_paise' => 1, 'qty_base' => 1, 'cost_paise' => 1, 'cost_rate' => '0.01',
            'mrp_paise' => 99999, 'pack_price_paise' => 1, 'tax_rate_percent' => '0', 'selling_price_paise' => 1,
        ]], $this->cash(6000) + [
            'totals' => ['total_paise' => 1, 'cost_paise' => 1], 'total_paise' => 1, 'paid_paise' => 999999, 'credit_paise' => 0,
            'invoice_no' => 'FAKE/1', 'status' => 'cancelled', 'store_id' => 999, 'user_id' => $this->owner->id, 'sale_date' => '2020-01-01',
        ])->assertCreated();

        $bill->assertJsonPath('totals.total_paise', 6000)->assertJsonPath('totals.paid_paise', 6000)->assertJsonPath('totals.credit_paise', 0)
            ->assertJsonPath('items.0.line_total_paise', 6000)->assertJsonPath('items.0.mrp_paise', 3000)->assertJsonPath('items.0.pack_price_paise', 3000)
            ->assertJsonPath('items.0.tax_rate_percent', '5.00')->assertJsonPath('status', 'completed')->assertJsonPath('sale_date', '2026-11-15')
            ->assertJsonPath('cashier', $this->cashier->name);
        $sale = Sale::sole();
        $this->assertNotSame('FAKE/1', $sale->invoice_no);
        $this->assertSame(4680, $sale->cost_paise);
        $this->assertSame($this->cashier->store_id, $sale->store_id);
        $this->assertSame($this->cashier->id, $sale->user_id);
        $this->assertSame(80, $this->sellable($crocin));
    }

    public function test_the_preview_and_the_bill_give_identical_lines_and_totals_for_the_same_cart(): void
    {
        $this->owner->store->putSetting('max_discount_percent', 10);
        $this->cashier->unsetRelation('store');
        $crocin = $this->medicine('Crocin 500 Tablet', batches: [['A', '2027-06', 1], ['B', '2028-05', 5]]);
        $soap = $this->general('Vim Bar', 2050, taxRate: 'GST 18%');
        $notebook = $this->general('Notebook', 6000, taxRate: 'GST 0% (Nil)');
        $lines = [
            ['product_id' => $crocin->id, 'unit' => 'base', 'qty' => 13],             // crosses batches A and B
            ['product_id' => $crocin->id, 'qty' => 1],                                // a whole strip from B only
            ['product_id' => $soap->id, 'qty' => 3, 'discount_percent' => 7.5],
            ['product_id' => $notebook->id, 'qty' => 1, 'discount_percent' => 10],
        ];

        $preview = $this->preview($lines)->assertOk()->json();
        $this->assertSame([], $preview['errors']);
        $this->assertSame(0, Sale::count());

        $bill = $this->sell($lines, $this->cash($preview['totals']['total_paise']))->assertCreated()->json();

        // The bill adds what was paid and what is owed; every other total must be the preview's, to the paisa.
        $this->assertSame($preview['totals'], array_diff_key($bill['totals'], ['paid_paise' => 1, 'credit_paise' => 1]));
        $this->assertSame($preview['doc_kind'], $bill['doc_kind']);
        $this->assertSame('invoice_cum_bill_of_supply', $bill['doc_kind']);
        // Cosmetic only: a nil-rated line's rate is '0' in the preview (SalePricer literal) and '0.00' on the
        // saved bill (decimal column), so the rate is compared as a number. Taxable rates agree as text ('5.00').
        $pick = fn (array $l) => [$l['batch_no'], $l['unit_code'], $l['qty'], $l['gross_paise'], $l['discount_paise'], $l['line_total_paise'], (float) $l['tax_rate_percent']];
        $this->assertSame(array_map($pick, $preview['lines']), array_map($pick, $bill['items']));
        $this->assertSame(['A', 'B', 'B', null, null], array_column($bill['items'], 'batch_no'));
        $this->assertSame(0, $bill['totals']['total_paise'] % 100);
        $this->assertSame([], app(StockLedger::class)->findMismatches());
    }

    // ---- Payments and udhar -----------------------------------------------------------------

    public function test_zero_negative_fractional_or_unknown_payments_and_too_many_parts_are_refused(): void
    {
        $soap = $this->general('Dettol Soap');
        $line = [['product_id' => $soap->id, 'qty' => 1]];

        $bad = [
            [['method' => 'cash', 'amount_paise' => 0]],
            [['method' => 'cash', 'amount_paise' => -5000]],
            [['method' => 'cash', 'amount_paise' => 50.5]],
            [['method' => 'cash', 'amount_paise' => '5000 rupees']],
            [['method' => 'cheque', 'amount_paise' => 5000]],
            [['amount_paise' => 5000]],
            [['method' => 'cash']],
            array_fill(0, 6, ['method' => 'cash', 'amount_paise' => 100]),
        ];
        foreach ($bad as $payments) {
            $this->sell($line, ['payments' => $payments])->assertStatus(422);
        }
        // A negative payment must not be able to cancel out another one.
        $this->sell($line, ['payments' => [['method' => 'cash', 'amount_paise' => 10000], ['method' => 'upi', 'amount_paise' => -5000]]])->assertStatus(422);

        $this->assertSame(20, $this->sellable($soap));
        $this->assertNothingHappened();
    }

    public function test_paying_less_than_the_total_without_a_customer_is_refused_and_leaves_nothing_behind(): void
    {
        $soap = $this->general('Dettol Soap');
        $line = [['product_id' => $soap->id, 'qty' => 2]]; // Rs 100

        $this->sell($line, $this->cash(9999))->assertStatus(409)->assertJsonPath('code', 'customer_required');
        $this->sell($line)->assertStatus(409)->assertJsonPath('code', 'customer_required');
        $this->sell($line, ['payments' => [['method' => 'cash', 'amount_paise' => 5000], ['method' => 'upi', 'amount_paise' => 4000]]])
            ->assertStatus(409)->assertJsonPath('code', 'customer_required');
        // customer_id of a customer that does not exist is not "a customer".
        $this->sell($line, ['customer_id' => 999999] + $this->cash(5000))->assertStatus(409)->assertJsonPath('code', 'customer_unavailable');

        $this->assertSame(20, $this->sellable($soap));
        $this->assertSame(0, Customer::count());
        $this->assertNothingHappened();
    }

    public function test_split_payment_parts_must_add_up_to_the_total_or_be_covered_by_udhar(): void
    {
        $soap = $this->general('Dettol Soap');
        $ramesh = $this->customer();
        $line = [['product_id' => $soap->id, 'qty' => 2]]; // Rs 100

        // More than the total, in two parts.
        $this->sell($line, ['customer_id' => $ramesh->id, 'payments' => [['method' => 'cash', 'amount_paise' => 6000], ['method' => 'upi', 'amount_paise' => 4100]]])
            ->assertStatus(409)->assertJsonPath('code', 'overpaid')->assertJsonPath('total_paise', 10000);
        $this->assertNothingHappened();

        // Less than the total with a customer: the difference is udhar, exactly.
        $this->sell($line, ['customer_id' => $ramesh->id, 'payments' => [['method' => 'cash', 'amount_paise' => 3000], ['method' => 'upi', 'amount_paise' => 2500]]])
            ->assertCreated()->assertJsonPath('totals.paid_paise', 5500)->assertJsonPath('totals.credit_paise', 4500)->assertJsonCount(2, 'payments');
        $this->assertSame(5500, (int) Payment::sum('amount_paise'));
        $this->assertSame(4500, $ramesh->refresh()->balance_paise);
        $this->assertSame(1, Sale::count());
    }

    public function test_udhar_over_the_limit_needs_the_override_permission_and_the_customer_row_is_untouched_when_refused(): void
    {
        $soap = $this->general('Dettol Soap');
        $limited = $this->customer(attributes: ['credit_limit_paise' => 5000]);
        $line = [['product_id' => $soap->id, 'qty' => 2]]; // Rs 100, limit Rs 50

        $this->sell($line, ['customer_id' => $limited->id])->assertStatus(409)->assertJsonPath('code', 'credit_limit_exceeded')
            ->assertJsonPath('limit_paise', 5000)->assertJsonPath('balance_paise', 0);
        $this->sell($line, ['customer_id' => $limited->id, 'override_credit_limit' => true])->assertStatus(409)->assertJsonPath('code', 'credit_limit_exceeded');
        $this->sell($line, ['customer_id' => $limited->id, 'override_credit_limit' => 'yes'])->assertStatus(422);
        // Part payment that still leaves the customer over the limit is refused the same way.
        $this->sell($line, ['customer_id' => $limited->id] + $this->cash(4000))->assertStatus(409)->assertJsonPath('code', 'credit_limit_exceeded');

        $this->assertSame(0, $limited->refresh()->balance_paise);
        $this->assertSame(0, $limited->ledger()->count());
        $this->assertNothingHappened();

        // Paying enough to stay within the limit goes through.
        $this->sell($line, ['customer_id' => $limited->id] + $this->cash(5000))->assertCreated()->assertJsonPath('totals.credit_paise', 5000);
        $this->assertSame(5000, $limited->refresh()->balance_paise);
    }

    // ---- Prescriptions and pharmacists ------------------------------------------------------

    public function test_a_schedule_h_medicine_without_complete_prescription_details_makes_no_bill_and_no_prescription_record(): void
    {
        $mox = $this->medicine('Mox 500 Capsule', 'H');
        $pharmacist = $this->userWithRole(RoleName::Pharmacist, ['is_pharmacist' => true, 'pharmacist_reg_no' => 'MSPC-1', 'pin' => '4321']);
        $approve = ['pharmacist' => ['user_id' => $pharmacist->id, 'pin' => '4321']];
        $line = [['product_id' => $mox->id, 'qty' => 1]];

        $incomplete = [
            [],
            ['prescription' => []],
            ['prescription' => ['prescriber_name' => 'Dr. Deshmukh']],
            ['prescription' => ['patient_name' => 'Sunita Jadhav']],
            ['prescription' => ['prescriber_name' => '   ', 'patient_name' => 'Sunita Jadhav']],
            ['prescription' => ['prescriber_name' => 'Dr. Deshmukh', 'patient_name' => '']],
        ];
        foreach ($incomplete as $rx) {
            $this->sell($line, $this->cash(3000) + $approve + $rx)->assertStatus(409)->assertJsonPath('code', 'prescription_required');
        }
        // A doctor of another shop cannot stand in for the prescriber details.
        $other = $this->otherShopOwner();
        $theirDoctor = Doctor::create(['store_id' => $other->store_id, 'name' => 'Dr. Else', 'search_text' => 'dr else', 'is_active' => true]);
        $this->sell($line, $this->cash(3000) + $approve + ['prescription' => ['doctor_id' => $theirDoctor->id, 'patient_name' => 'Sunita Jadhav']])
            ->assertStatus(409)->assertJsonPath('code', 'doctor_missing');
        // A prescription dated in the future is refused by validation.
        $this->sell($line, $this->cash(3000) + $approve + ['prescription' => ['prescriber_name' => 'Dr. Deshmukh', 'patient_name' => 'Sunita Jadhav', 'prescription_date' => '2026-11-16']])
            ->assertStatus(422);

        $this->assertSame(0, Prescription::count());
        $this->assertSame(100, $this->sellable($mox));
        $this->assertNothingHappened();
    }

    public function test_a_pharmacist_of_another_shop_or_an_inactive_one_cannot_approve_with_their_pin(): void
    {
        $mox = $this->medicine('Mox 500 Capsule', 'H');
        $rx = ['prescription' => ['prescriber_name' => 'Dr. Deshmukh', 'patient_name' => 'Sunita Jadhav']];
        $line = [['product_id' => $mox->id, 'qty' => 1]];

        $other = $this->otherShopOwner();
        $theirPharmacist = User::factory()->create(['store_id' => $other->store_id, 'is_pharmacist' => true, 'pharmacist_reg_no' => 'X-1', 'pin' => '4321']);
        $retired = $this->userWithRole(RoleName::Pharmacist, ['is_pharmacist' => true, 'pharmacist_reg_no' => 'MSPC-2', 'pin' => '4321', 'is_active' => false]);
        $notPharmacist = $this->owner; // an owner without a pharmacist registration

        foreach ([$theirPharmacist, $retired, $notPharmacist] as $user) {
            $this->sell($line, $this->cash(3000) + $rx + ['pharmacist' => ['user_id' => $user->id, 'pin' => '4321']])
                ->assertStatus(409)->assertJsonPath('code', 'pharmacist_required');
        }
        $this->getJson('/api/v1/pos/pharmacists')->assertOk()->assertJsonCount(0, 'data');

        $this->assertSame(0, Prescription::count());
        $this->assertNothingHappened();
    }

    // ---- Repeats, keys and numbering --------------------------------------------------------

    public function test_the_same_cart_id_with_different_goods_returns_the_first_bill_and_makes_nothing_new(): void
    {
        $soap = $this->general('My Soap');
        $rice = $this->general('Rice 1kg', 9000);
        $ulid = (string) Str::ulid();

        $first = $this->sell([['product_id' => $soap->id, 'qty' => 1]], ['ulid' => $ulid] + $this->cash(5000))
            ->assertCreated()->assertHeader('Idempotency-Replayed', 'false');

        // Documented behaviour (CompleteSale): a repeated cart id returns the bill already made. The
        // changed goods are not sold and no second bill exists; the screen is told it is a replay.
        $again = $this->sell([['product_id' => $rice->id, 'qty' => 5]], ['ulid' => $ulid] + $this->cash(45000))
            ->assertOk()->assertHeader('Idempotency-Replayed', 'true')
            ->assertJsonPath('invoice_no', $first->json('invoice_no'))->assertJsonPath('totals.total_paise', 5000)
            ->assertJsonPath('items.0.product_name', 'My Soap');
        $this->assertSame($first->json('id'), $again->json('id'));

        $this->assertSame(1, Sale::count());
        $this->assertSame(5000, (int) Payment::sum('amount_paise'));
        $this->assertSame(20, $this->sellable($rice));
        $this->assertSame(19, $this->sellable($soap));
        $this->assertSame([], app(StockLedger::class)->findMismatches());
    }

    public function test_the_same_cart_id_by_another_user_of_the_shop_replays_and_by_another_shop_is_refused(): void
    {
        $soap = $this->general('My Soap');
        $ulid = (string) Str::ulid();
        $first = $this->sell([['product_id' => $soap->id, 'qty' => 1]], ['ulid' => $ulid] + $this->cash(5000))->assertCreated();

        // Any counter of the same shop retrying the cart gets the same bill (the cashier may have moved PCs).
        $this->actingAs($this->owner)->sell([['product_id' => $soap->id, 'qty' => 3]], ['ulid' => $ulid] + $this->cash(15000))
            ->assertOk()->assertHeader('Idempotency-Replayed', 'true')->assertJsonPath('invoice_no', $first->json('invoice_no'));

        // Another shop using the same id gets neither our bill nor a bill of its own under that id.
        $other = $this->otherShopOwner();
        $theirs = $this->general('Their Soap', as: $other);
        $response = $this->actingAs($other)->sell([['product_id' => $theirs->id, 'qty' => 1]], ['ulid' => $ulid] + $this->cash(5000));
        $this->assertContains($response->status(), [409, 422]);
        $this->assertNotSame('My Soap', $response->json('items.0.product_name'));
        $this->assertNull($response->json('invoice_no'));

        $this->assertSame(1, Sale::count());
        $this->assertSame(19, $this->sellable($soap));
        $this->assertSame(20, $this->sellable($theirs));
    }

    public function test_the_sale_route_is_keyed_by_the_cart_id_not_the_header_and_cancel_demands_a_key(): void
    {
        $soap = $this->general('My Soap');
        $key = ['Idempotency-Key' => 'same-key-twice'];

        // Two different carts under one header key are two bills: the cart id is the documented repeat guard.
        $a = $this->postJson('/api/v1/sales', ['ulid' => (string) Str::ulid(), 'lines' => [['product_id' => $soap->id, 'qty' => 1]]] + $this->cash(5000), $key)->assertCreated();
        $b = $this->postJson('/api/v1/sales', ['ulid' => (string) Str::ulid(), 'lines' => [['product_id' => $soap->id, 'qty' => 1]]] + $this->cash(5000), $key)->assertCreated();
        $this->assertNotSame($a->json('invoice_no'), $b->json('invoice_no'));
        $this->assertSame(2, Sale::count());
        // A cart id is never optional.
        $this->postJson('/api/v1/sales', ['lines' => [['product_id' => $soap->id, 'qty' => 1]]] + $this->cash(5000), $key)->assertStatus(422);

        // Cancelling and returning are header-keyed and refuse without one (400), for someone allowed to cancel.
        $this->actingAs($this->owner);
        $this->postJson("/api/v1/sales/{$a->json('id')}/cancel", ['reason' => 'wrong bill'])
            ->assertStatus(400)->assertJsonPath('code', 'idempotency_key_missing');
        $this->postJson("/api/v1/sales/{$a->json('id')}/returns", ['lines' => []])
            ->assertStatus(400)->assertJsonPath('code', 'idempotency_key_missing');
        $this->assertSame('completed', Sale::find($a->json('id'))->status);
        $this->assertSame(18, $this->sellable($soap));
    }

    public function test_a_cashier_is_kept_off_cancel_stock_price_and_settings_routes(): void
    {
        $soap = $this->general('My Soap');
        $batch = StockBatch::where('product_id', $soap->id)->sole();
        $id = $this->sell([['product_id' => $soap->id, 'qty' => 1]], $this->cash(5000))->assertCreated()->json('id');
        $key = ['Idempotency-Key' => (string) Str::ulid()];

        $this->postJson("/api/v1/sales/{$id}/cancel", ['reason' => 'x'], $key)->assertForbidden();
        $this->postJson("/api/v1/stock/batches/{$batch->id}/adjust", ['qty' => 5, 'reason' => 'damage'], $key)->assertForbidden();
        $this->postJson("/api/v1/products/{$soap->id}/opening-stock", ['items' => [['qty' => 5, 'cost_paise' => 100]]], $key)->assertForbidden();
        $this->postJson('/api/v1/products/prices', ['items' => []], $key)->assertForbidden();
        $this->postJson('/api/v1/products', ['type' => 'general', 'name' => 'X'], $key)->assertForbidden();
        $this->putJson("/api/v1/products/{$soap->id}", ['name' => 'Renamed'], $key)->assertForbidden();
        $this->postJson('/api/v1/purchases', ['lines' => []], $key)->assertForbidden();
        $this->getJson('/api/v1/reports')->assertForbidden();
        $this->postJson('/api/v1/users', ['name' => 'Me Too', 'username' => 'metoo', 'password' => 'x', 'role' => 'owner'], $key)->assertForbidden();

        $this->assertSame('completed', Sale::find($id)->status);
        $this->assertSame(19, $batch->refresh()->qty_sellable);
        $this->assertSame('My Soap', $soap->fresh()->name);
        $this->assertSame(1, Sale::count());
    }

    public function test_bill_numbers_stay_sequential_through_repeats_refusals_and_users(): void
    {
        $soap = $this->general('My Soap');
        $line = fn (int $qty) => [['product_id' => $soap->id, 'qty' => $qty]];
        $repeat = ['ulid' => (string) Str::ulid()] + $this->cash(5000);

        $numbers = [];
        $numbers[] = $this->sell($line(1), $this->cash(5000))->assertCreated()->json('invoice_no');
        $numbers[] = $this->postJson('/api/v1/sales', ['lines' => $line(1)] + $repeat)->assertCreated()->json('invoice_no');
        $this->postJson('/api/v1/sales', ['lines' => $line(1)] + $repeat)->assertOk();          // the same cart again: no number used
        $this->postJson('/api/v1/sales', ['lines' => $line(1)] + $repeat)->assertOk();
        $this->sell($line(999), $this->cash(5000))->assertStatus(409);                             // refused: no number used
        $this->sell($line(1), $this->cash(9999))->assertStatus(409);                               // overpaid: no number used
        $this->sell($line(1), ['payments' => [['method' => 'cash', 'amount_paise' => 0]]])->assertStatus(422);
        $numbers[] = $this->actingAs($this->owner)->sell($line(1), $this->cash(5000))->assertCreated()->json('invoice_no');
        $numbers[] = $this->actingAs($this->cashier)->sell($line(1), $this->cash(5000))->assertCreated()->json('invoice_no');

        $this->assertSame(['26-27/000001', '26-27/000002', '26-27/000003', '26-27/000004'], $numbers);
        $this->assertSame(4, Sale::count());
        $this->assertSame(4, Sale::distinct('invoice_no')->count('invoice_no'));
        $this->assertSame(16, $this->sellable($soap));
    }

    // ---- Held bills -------------------------------------------------------------------------

    public function test_a_held_bill_of_another_shop_cannot_be_resumed_and_foreign_lines_are_dropped_when_resumed(): void
    {
        $other = $this->otherShopOwner();
        $theirs = $this->general('Their Soap', as: $other);
        $theirCustomer = $this->customer($other, ['name' => 'Their Customer']);
        $mine = $this->general('My Soap');

        // Holding a cart that names another shop's product and customer keeps neither usable.
        $held = $this->postJson('/api/v1/held-bills', ['label' => 'Patil kaka', 'customer_id' => $theirCustomer->id, 'lines' => [
            ['product_id' => $mine->id, 'qty' => 1], ['product_id' => $theirs->id, 'qty' => 1],
        ]])->assertCreated()->json();
        $this->assertNull(HeldBill::find($held['id'])->customer_id);

        $this->getJson('/api/v1/held-bills/'.$held['id'])->assertOk()
            ->assertJsonPath('customer', null)->assertJsonCount(1, 'lines')->assertJsonPath('lines.0.product.name', 'My Soap')
            ->assertJsonPath('dropped', ['Their Soap']);

        // The other shop sees nothing of it.
        $this->actingAs($other);
        $this->getJson('/api/v1/held-bills')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/held-bills/'.$held['id'])->assertNotFound();
        $this->deleteJson('/api/v1/held-bills/'.$held['id'])->assertNotFound();
        $this->assertSame(1, HeldBill::count());

        // Holding reserves nothing: the stock is still fully sellable to someone else.
        $this->actingAs($this->owner)->sell([['product_id' => $mine->id, 'qty' => 20]], $this->cash(100000))->assertCreated();
        $this->getJson('/api/v1/held-bills/'.$held['id'])->assertOk()->assertJsonPath('lines.0.product.stock_qty', 0);
    }

    // ---- Stock ledger after a sale ----------------------------------------------------------

    public function test_after_a_sale_the_movements_and_the_cached_stock_agree_line_by_line(): void
    {
        $crocin = $this->medicine('Crocin 500 Tablet', batches: [['A', '2027-06', 1], ['B', '2028-05', 5]]);
        $soap = $this->general('Dettol Soap');

        $bill = $this->sell([
            ['product_id' => $crocin->id, 'unit' => 'base', 'qty' => 13],
            ['product_id' => $soap->id, 'qty' => 2],
        ], $this->cash(13900))->assertCreated();
        $sale = Sale::find($bill->json('id'));

        $movements = InventoryMovement::where('type', 'sale')->where('source_id', $sale->id)->where('source_type', $sale->getMorphClass())->get();
        $this->assertCount(3, $movements);                           // A, B and the soap batch
        $this->assertSame(3, $sale->items()->count());
        $this->assertTrue($movements->every(fn ($m) => $m->qty_delta < 0 && $m->bucket === 'sellable' && $m->user_id === $this->cashier->id));

        foreach (StockBatch::whereIn('product_id', [$crocin->id, $soap->id])->get() as $batch) {
            // Cached quantity = sum of every movement of that batch (opening + sale).
            $ledger = (int) InventoryMovement::where('batch_id', $batch->id)->where('bucket', 'sellable')->sum('qty_delta');
            $this->assertSame($batch->qty_sellable, $ledger, "batch {$batch->batch_no}");
            // What the sale took from the batch = what its bill lines say, in base units.
            $sold = (int) $movements->where('batch_id', $batch->id)->sum('qty_delta');
            $this->assertSame(-$sold, (int) $sale->items()->where('batch_id', $batch->id)->sum('qty_base'), "batch {$batch->batch_no}");
        }
        $this->assertSame(0, StockBatch::where('batch_no', 'A')->sole()->qty_sellable);
        $this->assertSame(47, StockBatch::where('batch_no', 'B')->sole()->qty_sellable);
        $this->assertSame(18, $this->sellable($soap));
        $this->assertSame([], app(StockLedger::class)->findMismatches());
        $this->assertSame(13900, $sale->total_paise);
    }
}
