<?php

namespace Tests\Feature;

use App\Actions\SaveProduct;
use App\Domain\Catalog\ProductImporter;
use App\Domain\Inventory\StockLedger;
use App\Domain\Parties\SupplierLedger;
use App\Enums\GstMode;
use App\Enums\RoleName;
use App\Models\Category;
use App\Models\DrugSchedule;
use App\Models\InventoryMovement;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\PurchaseReturn;
use App\Models\StockAdjustment;
use App\Models\StockBatch;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\SupplierLedgerEntry;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use LogicException;
use Tests\TestCase;

/**
 * Release audit (December 2026): tries to break products, stock and purchases through the API.
 * Every refused request must leave nothing behind; every accepted one must keep the stock and supplier
 * ledgers in step with their cached totals.
 */
class AuditStockPurchasesTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $manager;

    private int $key = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-25 10:00', 'Asia/Kolkata'));
        $this->owner = $this->userWithRole(RoleName::Owner);
        $this->manager = $this->userWithRole(RoleName::StoreManager);
        $this->owner->store->update(['gst_mode' => GstMode::Regular, 'gstin' => '27AAAAA0000A1Z5', 'state_code' => '27']);
        $this->actingAs($this->owner);
    }

    // ---- helpers ------------------------------------------------------------------------------------------------

    private function unit(string $code): int
    {
        return Unit::where('code', $code)->value('id');
    }

    private function tax(string $name): int
    {
        return TaxRate::where('name', $name)->value('id');
    }

    private function headers(): array
    {
        return ['Idempotency-Key' => 'audit-'.(++$this->key)];
    }

    /** @return array<string, mixed> */
    private function medicineData(string $name = 'Crocin 500', array $overrides = []): array
    {
        return array_replace_recursive([
            'type' => 'medical', 'name' => $name, 'hsn_code' => '3004', 'tax_rate_id' => $this->tax('GST 5%'),
            'base_unit_id' => $this->unit('TAB'), 'pack_unit_id' => $this->unit('STRIP'), 'pack_size' => 10,
            'allow_loose_sale' => true, 'mrp_paise' => 3000, 'selling_price_paise' => 3000, 'min_stock' => 2,
            'medicine' => ['generic_name' => 'Paracetamol', 'drug_schedule_id' => DrugSchedule::where('code', 'NONE')->value('id')],
        ], $overrides);
    }

    private function medicine(string $name = 'Crocin 500', ?User $as = null): Product
    {
        return app(SaveProduct::class)->handle($as ?? $this->owner, $this->medicineData($name));
    }

    /** @return array<string, mixed> */
    private function generalData(string $name = 'Sugar 1kg', array $overrides = []): array
    {
        return $overrides + [
            'type' => 'general', 'name' => $name, 'tax_rate_id' => $this->tax('GST 5%'),
            'base_unit_id' => $this->unit('PCS'), 'mrp_paise' => 5000, 'selling_price_paise' => 4800,
        ];
    }

    private function general(string $name = 'Sugar 1kg', ?User $as = null): Product
    {
        return app(SaveProduct::class)->handle($as ?? $this->owner, $this->generalData($name));
    }

    private function addStock(Product $product, array $item, ?array $headers = null): TestResponse
    {
        return $this->postJson("/api/v1/products/{$product->id}/opening-stock", ['items' => [$item]], $headers ?? $this->headers());
    }

    private function medicineStock(Product $product, int $strips = 10, string $batch = 'B1', string $expiry = '2028-05'): StockBatch
    {
        $this->addStock($product, ['qty' => $strips, 'cost_paise' => 2000, 'batch_no' => $batch, 'expiry_month' => $expiry])->assertCreated();

        return StockBatch::where('product_id', $product->id)->where('batch_no', $batch)->firstOrFail();
    }

    private function adjust(StockBatch $batch, array $body): TestResponse
    {
        return $this->postJson("/api/v1/stock/batches/{$batch->id}/adjust", $body, $this->headers());
    }

    private function supplier(array $extra = []): Supplier
    {
        $response = $this->postJson('/api/v1/suppliers', $extra + [
            'name' => 'Mahalaxmi Pharma '.Str::random(5), 'mobile' => '9822000001',
            'gstin' => '27'.strtoupper(Str::random(13)), 'payment_terms_days' => 15,
        ]);
        $response->assertCreated();

        return Supplier::findOrFail($response->json('id'));
    }

    /** @param list<array<string, mixed>> $lines */
    private function draft(Supplier $supplier, array $lines, array $extra = []): TestResponse
    {
        return $this->postJson('/api/v1/purchases', $extra + [
            'supplier_id' => $supplier->id, 'supplier_invoice_no' => 'INV-'.Str::random(6), 'invoice_date' => '2026-12-24', 'lines' => $lines,
        ]);
    }

    private function medicineLine(Product $product, array $extra = []): array
    {
        return $extra + ['product_id' => $product->id, 'unit' => 'pack', 'qty' => 10, 'free_qty' => 1, 'rate_paise' => 2000, 'discount_percent' => 10, 'batch_no' => 'B501', 'expiry_month' => '2028-05', 'mrp_paise' => 3200];
    }

    private function generalLine(Product $product, array $extra = []): array
    {
        return $extra + ['product_id' => $product->id, 'qty' => 10, 'rate_paise' => 4000];
    }

    private function keyedPost(string $key, string $uri, array $body = []): TestResponse
    {
        return $this->postJson($uri, $body, ['Idempotency-Key' => $key]);
    }

    private function confirm(int $purchaseId, ?array $payment = null, ?string $key = null): TestResponse
    {
        return $this->keyedPost($key ?? (string) Str::uuid(), "/api/v1/purchases/{$purchaseId}/confirm", $payment ? ['payment' => $payment] : []);
    }

    private function pay(Supplier $supplier, int $amount, ?int $purchaseId = null, ?string $key = null): TestResponse
    {
        return $this->keyedPost($key ?? (string) Str::uuid(), "/api/v1/suppliers/{$supplier->id}/payments",
            ['amount_paise' => $amount, 'method' => 'cash'] + ($purchaseId ? ['purchase_id' => $purchaseId] : []));
    }

    private function cancel(int $purchaseId, string $reason = 'Entered twice'): TestResponse
    {
        return $this->keyedPost((string) Str::uuid(), "/api/v1/purchases/{$purchaseId}/cancel", ['reason' => $reason]);
    }

    /** @param list<array{batch_id: int, bucket: string, qty_base: int}> $lines */
    private function returnToSupplier(Supplier $supplier, array $lines, array $extra = []): TestResponse
    {
        return $this->keyedPost((string) Str::uuid(), '/api/v1/purchase-returns', $extra + [
            'supplier_id' => $supplier->id, 'reason' => 'Damaged in transit', 'settlement' => 'reduce_balance', 'lines' => $lines,
        ]);
    }

    /** A confirmed general purchase of 10 pieces at Rs 40 (+5% = Rs 420): [purchase id, batch, product]. */
    private function confirmedGeneral(Supplier $supplier, ?array $payment = null): array
    {
        $product = $this->general('Sugar '.Str::random(5));
        $id = $this->draft($supplier, [$this->generalLine($product)])->assertCreated()->json('id');
        $this->confirm($id, $payment)->assertOk();

        return [$id, StockBatch::where('product_id', $product->id)->firstOrFail(), $product];
    }

    /** A second shop with an owner, a general product, a stocked batch and a supplier of its own. */
    private function otherShop(): array
    {
        $store = Store::create(['name' => 'Other Shop']);
        $stranger = User::factory()->create(['store_id' => $store->id]);
        $stranger->assignRole(RoleName::Owner->value);
        $product = $this->general('Foreign Sugar', $stranger);
        $supplier = Supplier::create(['ulid' => (string) Str::ulid(), 'store_id' => $store->id, 'name' => 'Foreign Supplier', 'search_text' => 'foreign supplier'])->refresh();
        $batch = DB::transaction(function () use ($product, $stranger, $store) {
            $batch = StockBatch::create(['store_id' => $store->id, 'product_id' => $product->id, 'mrp_paise' => 5000, 'selling_price_paise' => 4800, 'cost_rate' => '4000.000000', 'received_date' => '2026-12-01'])->refresh();
            $adjustment = StockAdjustment::create(['ulid' => (string) Str::ulid(), 'store_id' => $store->id, 'reason' => 'opening', 'adjust_date' => '2026-12-01', 'user_id' => $stranger->id]);
            app(StockLedger::class)->record($batch, StockLedger::SELLABLE, 10, 'opening', $adjustment, $stranger->id);

            return $batch->refresh();
        });

        return [$stranger, $product, $supplier, $store, $batch];
    }

    private function assertInvariants(): void
    {
        $this->assertSame([], app(StockLedger::class)->findMismatches(), 'stock caches disagree with the movements');
        $this->assertSame([], app(SupplierLedger::class)->findMismatches(), 'supplier balances disagree with the ledger');
    }

    private function assertRefusedByModel(callable $attempt, string $what): void
    {
        try {
            $attempt();
        } catch (LogicException) {
            return;
        }
        $this->fail("$what was allowed by the model guard.");
    }

    /** @param list<list<string>> $rows */
    private function csv(array $rows): UploadedFile
    {
        $out = fopen('php://memory', 'w+');
        fputcsv($out, ProductImporter::COLUMNS);
        foreach ($rows as $row) {
            fputcsv($out, $row);
        }
        rewind($out);

        return UploadedFile::fake()->createWithContent('products.csv', stream_get_contents($out));
    }

    private function csvRow(array $overrides = []): array
    {
        return array_values(array_merge(array_combine(ProductImporter::COLUMNS, ProductImporter::EXAMPLE_ROWS[0]), $overrides));
    }

    // ---- opening stock --------------------------------------------------------------------------------------------

    public function test_opening_stock_refuses_zero_negative_fractional_and_non_numeric_quantities(): void
    {
        $product = $this->medicine();
        $good = ['cost_paise' => 2000, 'batch_no' => 'B1', 'expiry_month' => '2028-05'];

        foreach ([0, -1, 1.5, '1.5', 'ten', null, 10000001] as $qty) {
            $this->addStock($product, ['qty' => $qty] + $good)->assertStatus(422)->assertJsonValidationErrors(['items.0.qty']);
        }
        // A quantity typed as digits is still a whole number.
        $this->addStock($product, ['qty' => '2'] + $good)->assertCreated();

        $this->assertSame(1, StockBatch::count());
        $this->assertSame(20, StockBatch::sole()->qty_sellable);
        $this->assertSame(1, StockAdjustment::count());
        $this->assertSame(1, InventoryMovement::count());
        $this->assertInvariants();
    }

    public function test_opening_stock_refuses_a_past_expiry_month_but_takes_the_current_month(): void
    {
        $product = $this->medicine();
        $line = ['qty' => 1, 'cost_paise' => 2000, 'batch_no' => 'OLD'];

        $this->addStock($product, $line + ['expiry_month' => '2026-11'])->assertStatus(409)->assertJsonPath('code', 'already_expired');
        $this->addStock($product, $line + ['expiry_month' => '2020-01'])->assertStatus(409)->assertJsonPath('code', 'already_expired');
        $this->addStock($product, $line + ['expiry_month' => '2026-13'])->assertStatus(422);
        $this->addStock($product, $line + ['expiry_month' => '05/2028'])->assertStatus(422);
        $this->addStock($product, $line + ['expiry_month' => '2028-05-31'])->assertStatus(422);
        $this->assertSame(0, StockBatch::count());
        $this->assertSame(0, StockAdjustment::count(), 'a refused request left its adjustment header behind');

        // The pack says 12/2026: it may be sold until 31 December.
        $this->addStock($product, $line + ['expiry_month' => '2026-12'])->assertCreated();
        $this->assertSame('2026-12-31', StockBatch::sole()->expiry_date->toDateString());
        $this->getJson("/api/v1/products/{$product->id}")->assertJsonPath('stock_qty', 10)->assertJsonPath('expired_qty', 0);

        // The day after, it is expired stock and cannot be counted up.
        Carbon::setTestNow(Carbon::parse('2027-01-01 09:00', 'Asia/Kolkata'));
        $this->getJson("/api/v1/products/{$product->id}")->assertJsonPath('stock_qty', 0)->assertJsonPath('expired_qty', 10);
        $this->adjust(StockBatch::sole(), ['action' => 'count_correction', 'qty' => 11, 'note' => 'Found one'])->assertStatus(409)->assertJsonPath('code', 'already_expired');
    }

    public function test_opening_stock_with_a_zero_cost_is_valued_at_nothing_and_a_negative_cost_is_refused(): void
    {
        $product = $this->medicine();
        $line = ['qty' => 3, 'batch_no' => 'FREE', 'expiry_month' => '2028-05'];

        $this->addStock($product, $line + ['cost_paise' => -1])->assertStatus(422)->assertJsonValidationErrors(['items.0.cost_paise']);
        $this->addStock($product, $line + ['cost_paise' => 100000001])->assertStatus(422);
        $this->addStock($product, $line)->assertStatus(422)->assertJsonValidationErrors(['items.0.cost_paise']);
        $this->assertSame(0, StockBatch::count());

        $this->addStock($product, $line + ['cost_paise' => 0])->assertCreated();
        $batch = StockBatch::sole();
        $this->assertSame('0.000000', (string) $batch->cost_rate);
        $this->assertSame(30, $batch->qty_sellable);
        $this->getJson("/api/v1/products/{$product->id}")->assertJsonPath('batches.0.cost_paise', 0)->assertJsonPath('batches.0.value_paise', 0);
        $this->getJson('/api/v1/stock/summary')->assertJsonPath('stock_value_paise', 0);
        $this->assertInvariants();
    }

    public function test_opening_stock_and_adjustments_on_another_shops_product_or_batch_are_not_found(): void
    {
        [$stranger, $foreignProduct, , , $foreignBatch] = $this->otherShop();
        $this->actingAs($this->manager);

        $this->addStock($foreignProduct, ['qty' => 1, 'cost_paise' => 100])->assertNotFound();
        $this->adjust($foreignBatch, ['action' => 'write_off_damage', 'qty' => 1, 'note' => 'Broke'])->assertNotFound();
        $this->postJson('/api/v1/stock/count', ['note' => 'Count', 'items' => [['batch_id' => $foreignBatch->id, 'counted_qty' => 0]]], $this->headers())->assertNotFound();
        $this->getJson("/api/v1/products/{$foreignProduct->id}")->assertNotFound();
        $this->getJson("/api/v1/products/{$foreignProduct->id}/movements")->assertNotFound();

        $this->assertSame(10, $foreignBatch->fresh()->qty_sellable);
        $this->assertSame(1, InventoryMovement::count());
        $this->assertSame(1, StockAdjustment::count());

        // And their owner sees nothing of ours.
        $mine = $this->medicine();
        $this->medicineStock($mine);
        $this->actingAs($stranger);
        $this->getJson('/api/v1/stock/count')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Foreign Sugar');
        $this->getJson('/api/v1/stock/batches?status=expiring&days=730')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/stock/summary')->assertOk()->assertJsonPath('products', 1);
        $this->assertNotNull($foreignBatch);
    }

    // ---- adjustments and counts -----------------------------------------------------------------------------------

    public function test_no_adjustment_can_take_a_bucket_below_zero(): void
    {
        $product = $this->medicine();
        $batch = $this->medicineStock($product, 2); // 20 tablets

        $this->adjust($batch, ['action' => 'write_off_damage', 'qty' => 21, 'note' => 'Dropped'])->assertStatus(409)->assertJsonPath('code', 'insufficient_stock')->assertJsonPath('available', 20);
        $this->adjust($batch, ['action' => 'write_off_expiry', 'qty' => 21, 'note' => 'Expired'])->assertStatus(409)->assertJsonPath('code', 'insufficient_stock');
        $this->adjust($batch, ['action' => 'mark_unsellable', 'qty' => 21, 'note' => 'Wet'])->assertStatus(409)->assertJsonPath('code', 'insufficient_stock');
        // The unsellable bucket is empty: nothing can be written off from it.
        $this->adjust($batch, ['action' => 'write_off_damage', 'qty' => 1, 'bucket' => 'unsellable', 'note' => 'Nothing there'])->assertStatus(409)->assertJsonPath('code', 'insufficient_stock')->assertJsonPath('available', 0);
        // A negative count is not a count.
        $this->adjust($batch, ['action' => 'count_correction', 'qty' => -1, 'note' => 'Minus'])->assertStatus(422);
        $this->adjust($batch, ['action' => 'write_off_damage', 'qty' => 0, 'note' => 'Zero'])->assertStatus(422);
        $this->adjust($batch, ['action' => 'steal', 'qty' => 1, 'note' => 'Odd'])->assertStatus(422);
        $this->adjust($batch, ['action' => 'write_off_damage', 'qty' => 1, 'bucket' => 'lost', 'note' => 'Odd'])->assertStatus(422);

        $batch->refresh();
        $this->assertSame([20, 0], [$batch->qty_sellable, $batch->qty_unsellable]);
        $this->assertSame(1, InventoryMovement::count());
        $this->assertSame(1, StockAdjustment::count(), 'a refused adjustment left its header behind');
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'stock.adjusted')->count());

        // Exactly what is there may go.
        $this->adjust($batch, ['action' => 'mark_unsellable', 'qty' => 20, 'note' => 'All wet'])->assertCreated()->assertJson(['qty_sellable' => 0, 'qty_unsellable' => 20]);
        $this->adjust($batch, ['action' => 'write_off_damage', 'qty' => 20, 'bucket' => 'unsellable', 'note' => 'Thrown away'])->assertCreated()->assertJson(['qty_sellable' => 0, 'qty_unsellable' => 0]);
        $this->adjust($batch, ['action' => 'write_off_damage', 'qty' => 1, 'bucket' => 'unsellable', 'note' => 'Once more'])->assertStatus(409);
        $this->assertInvariants();
    }

    public function test_an_expired_batch_can_only_be_counted_down_and_the_whole_count_rolls_back_with_it(): void
    {
        $product = $this->medicine();
        $good = $this->medicineStock($product, 10, 'GOOD', '2028-05');
        Carbon::setTestNow(Carbon::parse('2026-01-05 10:00', 'Asia/Kolkata'));
        $old = $this->medicineStock($product, 2, 'OLD', '2026-01');
        Carbon::setTestNow(Carbon::parse('2026-12-25 10:00', 'Asia/Kolkata'));
        $this->assertTrue($old->fresh()->isExpired());

        // One expired batch counted up refuses the whole sheet; the good batch keeps its stock.
        $this->postJson('/api/v1/stock/count', ['note' => 'Year end', 'items' => [
            ['batch_id' => $good->id, 'counted_qty' => 90],
            ['batch_id' => $old->id, 'counted_qty' => 21],
        ]], $this->headers())->assertStatus(409)->assertJson(['code' => 'already_expired', 'line' => 1, 'batch_id' => $old->id]);
        $this->assertSame(100, $good->fresh()->qty_sellable);
        $this->assertSame(20, $old->fresh()->qty_sellable);
        $this->assertSame(2, InventoryMovement::count());
        $this->assertSame(2, StockAdjustment::count(), 'the refused count left adjustment headers behind');

        // The single-batch screen refuses the same, and the count sheet flags the batch.
        $this->adjust($old, ['action' => 'count_correction', 'qty' => 21, 'note' => 'Found one'])->assertStatus(409)->assertJsonPath('code', 'already_expired');
        $sheet = $this->getJson('/api/v1/stock/count')->assertOk()->json('data.0.batches');
        $this->assertSame(['GOOD' => false, 'OLD' => true], collect($sheet)->pluck('expired', 'batch_no')->sortKeys()->all());

        // Down is fine, to zero included; the same count again is a no-change refusal.
        $this->postJson('/api/v1/stock/count', ['note' => 'Year end', 'items' => [['batch_id' => $old->id, 'counted_qty' => 0]]], $this->headers())->assertCreated()->assertJson(['changed' => 1]);
        $this->adjust($old, ['action' => 'count_correction', 'qty' => 0, 'note' => 'Again'])->assertStatus(409)->assertJsonPath('code', 'no_change');
        $this->assertSame(0, $old->fresh()->qty_sellable);
        $this->assertInvariants();
    }

    public function test_a_count_needs_a_real_note_and_distinct_batches_and_sees_only_this_shops_sheet(): void
    {
        $product = $this->medicine();
        $batch = $this->medicineStock($product, 10);
        [$stranger] = $this->otherShop();

        $count = fn (array $body) => $this->postJson('/api/v1/stock/count', $body, $this->headers());
        $count(['note' => 'ab', 'items' => [['batch_id' => $batch->id, 'counted_qty' => 90]]])->assertStatus(422)->assertJsonValidationErrors(['note']);
        $count(['note' => '', 'items' => [['batch_id' => $batch->id, 'counted_qty' => 90]]])->assertStatus(422)->assertJsonValidationErrors(['note']);
        $count(['items' => [['batch_id' => $batch->id, 'counted_qty' => 90]]])->assertStatus(422)->assertJsonValidationErrors(['note']);
        $count(['note' => 'Counted twice', 'items' => [['batch_id' => $batch->id, 'counted_qty' => 90], ['batch_id' => $batch->id, 'counted_qty' => 80]]])
            ->assertStatus(422)->assertJsonValidationErrors(['items.0.batch_id']);
        $count(['note' => 'Counted', 'items' => []])->assertStatus(422);
        $count(['note' => 'Counted', 'items' => [['batch_id' => $batch->id, 'counted_qty' => -1]]])->assertStatus(422);
        $count(['note' => 'Counted', 'items' => [['batch_id' => $batch->id, 'counted_qty' => 1.5]]])->assertStatus(422);
        $this->postJson('/api/v1/stock/count', ['note' => 'Counted', 'items' => [['batch_id' => $batch->id, 'counted_qty' => 90]]])->assertStatus(400)->assertJsonPath('code', 'idempotency_key_missing');
        $this->assertSame(100, $batch->fresh()->qty_sellable);
        $this->assertSame(1, InventoryMovement::where('batch_id', $batch->id)->count());

        // The sheet shows only this shop; the stranger cannot count our batch.
        $this->assertSame(['Crocin 500'], collect($this->getJson('/api/v1/stock/count')->assertOk()->json('data'))->pluck('name')->all());
        $this->actingAs($stranger);
        $this->postJson('/api/v1/stock/count', ['note' => 'Counted', 'items' => [['batch_id' => $batch->id, 'counted_qty' => 0]]], $this->headers())->assertNotFound();
        $this->assertSame(100, $batch->fresh()->qty_sellable);
        $this->assertInvariants();
    }

    // ---- product save ------------------------------------------------------------------------------------------

    public function test_product_save_refuses_a_pack_size_below_two_and_a_selling_price_above_mrp(): void
    {
        foreach ([0, 1, -5, 1.5, 'ten', 1000001] as $size) {
            $this->postJson('/api/v1/products', $this->medicineData('Crocin 500', ['pack_size' => $size]))->assertStatus(422)->assertJsonValidationErrors(['pack_size']);
        }
        // A pack unit needs a pack size at all.
        $data = $this->medicineData();
        unset($data['pack_size']);
        $this->postJson('/api/v1/products', $data)->assertStatus(422)->assertJsonValidationErrors(['pack_size']);

        $this->postJson('/api/v1/products', $this->medicineData('Crocin 500', ['mrp_paise' => 3000, 'selling_price_paise' => 3001]))->assertStatus(422)->assertJsonValidationErrors(['selling_price_paise']);
        $this->postJson('/api/v1/products', $this->generalData('Soap', ['mrp_paise' => 1000, 'selling_price_paise' => 1001]))->assertStatus(422)->assertJsonValidationErrors(['selling_price_paise']);
        $this->postJson('/api/v1/products', $this->generalData('Soap', ['selling_price_paise' => 0]))->assertStatus(422)->assertJsonValidationErrors(['selling_price_paise']);
        $this->postJson('/api/v1/products', $this->generalData('Soap', ['selling_price_paise' => -1]))->assertStatus(422);
        $this->postJson('/api/v1/products', $this->generalData('Soap', ['mrp_paise' => -1]))->assertStatus(422)->assertJsonValidationErrors(['mrp_paise']);
        $this->assertSame(0, Product::count());
        $this->assertSame(0, DB::table('product_price_history')->count());

        // No MRP (loose goods) with any selling price is fine; MRP equal to the price is fine.
        $this->postJson('/api/v1/products', $this->generalData('Loose Sugar', ['mrp_paise' => 0, 'selling_price_paise' => 4400]))->assertCreated();
        $this->postJson('/api/v1/products', $this->generalData('Soap', ['mrp_paise' => 1000, 'selling_price_paise' => 1000]))->assertCreated();
        $this->assertSame(2, Product::count());
    }

    public function test_product_save_refuses_a_disabled_tax_rate_unknown_units_a_disabled_schedule_and_a_foreign_category(): void
    {
        $gst18 = TaxRate::where('name', 'GST 18%')->firstOrFail();
        $gst18->update(['is_active' => false]);
        $this->postJson('/api/v1/products', $this->generalData('Soap', ['tax_rate_id' => $gst18->id]))->assertStatus(422)->assertJsonValidationErrors(['tax_rate_id']);
        $this->postJson('/api/v1/products', $this->generalData('Soap', ['tax_rate_id' => 999999]))->assertStatus(422)->assertJsonValidationErrors(['tax_rate_id']);
        $this->postJson('/api/v1/products', $this->generalData('Soap', ['tax_rate_id' => null]))->assertStatus(422)->assertJsonValidationErrors(['tax_rate_id']);

        $this->postJson('/api/v1/products', $this->generalData('Soap', ['base_unit_id' => 999999]))->assertStatus(422)->assertJsonValidationErrors(['base_unit_id']);
        $this->postJson('/api/v1/products', $this->medicineData('Crocin 500', ['pack_unit_id' => 999999]))->assertStatus(422)->assertJsonValidationErrors(['pack_unit_id']);
        $this->postJson('/api/v1/products', $this->medicineData('Crocin 500', ['pack_unit_id' => $this->unit('TAB')]))->assertStatus(422)->assertJsonValidationErrors(['pack_unit_id']);

        $x = DrugSchedule::where('code', 'X')->firstOrFail();
        $this->assertFalse($x->is_enabled);
        $this->postJson('/api/v1/products', $this->medicineData('Crocin 500', ['medicine' => ['drug_schedule_id' => $x->id]]))->assertStatus(422)->assertJsonValidationErrors(['medicine.drug_schedule_id']);
        $this->postJson('/api/v1/products', $this->medicineData('Crocin 500', ['medicine' => ['drug_schedule_id' => 999999]]))->assertStatus(422);
        $this->postJson('/api/v1/products', $this->medicineData('Crocin 500', ['medicine' => ['dosage_form' => 'potion']]))->assertStatus(422)->assertJsonValidationErrors(['medicine.dosage_form']);

        [, , , $otherStore] = $this->otherShop();
        $foreignCategory = Category::create(['store_id' => $otherStore->id, 'name' => 'Their Shelf', 'scope' => 'general', 'sort_order' => 1]);
        $this->postJson('/api/v1/products', $this->generalData('Soap', ['category_id' => $foreignCategory->id]))->assertStatus(422)->assertJsonValidationErrors(['category_id']);

        // A general item carrying medicine fields does not get a medicine record.
        $soap = $this->postJson('/api/v1/products', $this->generalData('Soap', ['medicine' => ['generic_name' => 'Nothing', 'drug_schedule_id' => DrugSchedule::where('code', 'H')->value('id')]]))->assertCreated()->json('id');
        $this->assertNull(Product::findOrFail($soap)->medicine);
        $this->assertSame(1, Product::where('store_id', $this->owner->store_id)->count());
    }

    public function test_a_barcode_is_unique_within_the_shop_but_another_shop_may_use_the_same_one(): void
    {
        $first = $this->postJson('/api/v1/products', $this->generalData('Parle-G 50g', ['barcodes' => [['barcode' => '8901719100017']]]))->assertCreated()->json('id');

        $this->postJson('/api/v1/products', $this->generalData('Parle-G 100g', ['barcodes' => [['barcode' => '8901719100017']]]))->assertStatus(422)->assertJsonValidationErrors(['barcodes.0.barcode']);
        // The same barcode twice on one product, or as a loose-unit code of the same product, is refused too.
        $this->postJson('/api/v1/products', $this->generalData('Parle-G 100g', ['barcodes' => [['barcode' => '1234567890123'], ['barcode' => '1234567890123', 'unit' => 'base']]]))->assertStatus(422)->assertJsonValidationErrors(['barcodes.0.barcode']);
        $this->postJson('/api/v1/products', $this->generalData('Parle-G 100g', ['barcodes' => [['barcode' => '12']]]))->assertStatus(422);
        $this->postJson('/api/v1/products', $this->generalData('Parle-G 100g', ['barcodes' => [['barcode' => '=cmd|calc']]]))->assertStatus(422);
        // Moving the barcode onto a second product through an edit is refused as well.
        $second = $this->postJson('/api/v1/products', $this->generalData('Parle-G 100g'))->assertCreated()->json('id');
        $this->putJson("/api/v1/products/{$second}", $this->generalData('Parle-G 100g', ['barcodes' => [['barcode' => '8901719100017']], 'version' => 1]))->assertStatus(422)->assertJsonValidationErrors(['barcodes.0.barcode']);
        // Editing the owner of the barcode keeps it (not a clash with itself).
        $this->putJson("/api/v1/products/{$first}", $this->generalData('Parle-G 50g', ['barcodes' => [['barcode' => '8901719100017']], 'version' => 1, 'rack_location' => 'B2']))->assertOk()->assertJsonPath('barcodes.0.barcode', '8901719100017');
        $this->assertSame(1, DB::table('product_barcodes')->where('barcode', '8901719100017')->count());

        // Another shop sells the same biscuit.
        [$stranger] = $this->otherShop();
        $this->actingAs($stranger)->postJson('/api/v1/products', $this->generalData('Parle-G 50g', ['barcodes' => [['barcode' => '8901719100017']]]))->assertCreated();
        $this->assertSame(2, DB::table('product_barcodes')->where('barcode', '8901719100017')->count());
        // Scanning it in our shop finds only ours.
        $this->actingAs($this->owner)->getJson('/api/v1/products?search=8901719100017')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $first)->assertJsonPath('matched_barcode', true);
    }

    public function test_type_and_units_are_locked_once_stock_exists(): void
    {
        $product = $this->medicine();
        $this->medicineStock($product, 1);
        $version = $product->fresh()->version;
        $edit = fn (array $overrides) => $this->putJson("/api/v1/products/{$product->id}", $this->medicineData('Crocin 500', ['version' => $version] + $overrides));

        $edit(['type' => 'general'])->assertStatus(409)->assertJsonPath('code', 'units_locked');
        $edit(['pack_size' => 15])->assertStatus(409)->assertJsonPath('code', 'units_locked');
        $edit(['pack_unit_id' => $this->unit('BOX')])->assertStatus(409)->assertJsonPath('code', 'units_locked');
        $edit(['base_unit_id' => $this->unit('CAP')])->assertStatus(409)->assertJsonPath('code', 'units_locked');
        // Dropping the pack unit altogether (pricing per tablet) changes the units too.
        $data = $this->medicineData('Crocin 500', ['version' => $version]);
        unset($data['pack_unit_id'], $data['pack_size']);
        $this->putJson("/api/v1/products/{$product->id}", $data)->assertStatus(409)->assertJsonPath('code', 'units_locked');

        $fresh = $product->fresh()->load('units.unit');
        $this->assertSame('medical', $fresh->type);
        $this->assertSame($version, $fresh->version);
        $this->assertSame(10, $fresh->pricingUnit()->factor_to_base);
        $this->assertSame(['TAB', 'STRIP'], $fresh->units->sortBy('factor_to_base')->pluck('unit.code')->values()->all());
        $this->assertNotNull($fresh->medicine);
        $this->assertSame(10, StockBatch::sole()->qty_sellable);

        // Other fields still move; the same units sent back unchanged are accepted.
        $edit(['rack_location' => 'C3', 'selling_price_paise' => 2900])->assertOk()->assertJsonPath('rack_location', 'C3')->assertJsonPath('selling_price_paise', 2900);
    }

    public function test_a_stale_version_edit_is_refused_and_changes_nothing(): void
    {
        $id = $this->postJson('/api/v1/products', $this->generalData('Soap'))->assertCreated()->assertJsonPath('version', 1)->json('id');
        $this->putJson("/api/v1/products/{$id}", $this->generalData('Soap', ['version' => 1, 'selling_price_paise' => 4500]))->assertOk()->assertJsonPath('version', 2);

        // A screen still on version 1 (or on a made-up one) cannot overwrite the later save.
        $this->putJson("/api/v1/products/{$id}", $this->generalData('Soap Renamed', ['version' => 1, 'selling_price_paise' => 4000]))->assertStatus(409)->assertJsonPath('code', 'stale_version');
        $this->putJson("/api/v1/products/{$id}", $this->generalData('Soap Renamed', ['version' => 3, 'selling_price_paise' => 4000]))->assertStatus(409)->assertJsonPath('code', 'stale_version');
        $this->putJson("/api/v1/products/{$id}", $this->generalData('Soap Renamed', ['version' => 'two']))->assertStatus(422);

        $product = Product::findOrFail($id);
        $this->assertSame(['Soap', 4500, 2], [$product->name, $product->selling_price_paise, $product->version]);
        $this->assertSame(1, DB::table('product_price_history')->where('product_id', $id)->where('source', 'product_edit')->count());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'products.updated')->count());
    }

    // ---- bulk prices --------------------------------------------------------------------------------------------

    public function test_a_bulk_price_update_is_refused_whole_for_a_stale_version_a_price_above_mrp_or_a_foreign_product(): void
    {
        $crocin = $this->medicine();
        $batch = $this->medicineStock($crocin);
        $soap = $this->general('Soap');
        [, $foreign] = $this->otherShop();
        $post = fn (array $items) => $this->postJson('/api/v1/products/prices', ['apply_to_stock' => true, 'items' => $items], $this->headers());
        $crocinLine = ['id' => $crocin->id, 'version' => $crocin->version, 'mrp_paise' => 3000, 'selling_price_paise' => 2800];

        $post([$crocinLine, ['id' => $soap->id, 'version' => $soap->version + 1, 'mrp_paise' => 5000, 'selling_price_paise' => 4500]])
            ->assertStatus(409)->assertJson(['code' => 'stale_version', 'line' => 1, 'product_id' => $soap->id]);
        $post([$crocinLine, ['id' => $soap->id, 'version' => $soap->version, 'mrp_paise' => 5000, 'selling_price_paise' => 5001]])
            ->assertStatus(409)->assertJson(['code' => 'price_above_mrp', 'line' => 1, 'product_id' => $soap->id]);
        $post([$crocinLine, ['id' => $foreign->id, 'version' => $foreign->version, 'mrp_paise' => 5000, 'selling_price_paise' => 4500]])
            ->assertStatus(409)->assertJson(['code' => 'product_not_found']);
        $post([$crocinLine, ['id' => 999999, 'version' => 1, 'mrp_paise' => 5000, 'selling_price_paise' => 4500]])
            ->assertStatus(409)->assertJson(['code' => 'product_not_found']);
        $post([$crocinLine, $crocinLine])->assertStatus(422); // the same product twice
        // A batch's printed MRP caps the price when none is typed for the product.
        $post([['id' => $crocin->id, 'version' => $crocin->version, 'mrp_paise' => 0, 'selling_price_paise' => 3001]])
            ->assertStatus(409)->assertJson(['code' => 'price_above_mrp', 'line' => 0, 'batch_id' => $batch->id]);

        // The first (good) line was rolled back every time.
        $this->assertSame([3000, 3000, 1], [$crocin->fresh()->mrp_paise, $crocin->fresh()->selling_price_paise, $crocin->fresh()->version]);
        $this->assertSame([3000, 3000], [$batch->fresh()->mrp_paise, $batch->fresh()->selling_price_paise]);
        $this->assertSame(4800, $soap->fresh()->selling_price_paise);
        $this->assertSame(4800, $foreign->fresh()->selling_price_paise);
        $this->assertSame(0, DB::table('product_price_history')->where('source', 'bulk_price')->count());
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'products.prices_updated')->count());

        // Clean lines go through once; a replay with the same key changes nothing more.
        $key = 'bulk-'.Str::random(8);
        $body = ['apply_to_stock' => true, 'items' => [$crocinLine]];
        $this->postJson('/api/v1/products/prices', $body, ['Idempotency-Key' => $key])->assertCreated()->assertJson(['updated' => 1, 'batches_updated' => 1]);
        $this->postJson('/api/v1/products/prices', $body, ['Idempotency-Key' => $key])->assertCreated()->assertHeader('Idempotency-Replayed', 'true');
        $this->assertSame(2, $crocin->fresh()->version);
        $this->assertSame(2, DB::table('product_price_history')->where('source', 'bulk_price')->count()); // product + batch selling price
    }

    // ---- CSV import ---------------------------------------------------------------------------------------------

    public function test_a_formula_cell_in_the_import_never_reaches_a_spreadsheet_as_a_formula(): void
    {
        $formula = '=HYPERLINK("http://evil.example/x","Click")';
        $file = $this->csv([
            $this->csvRow(['Name' => $formula, 'Barcodes' => '']),
            $this->csvRow(['Name' => 'Plain Tablet', 'Type' => 'medical', 'Barcodes' => '', 'Rack' => '+A1', 'Brand' => '-Brand', 'Local name' => '@local', 'Batch no' => '=B1']),
        ]);

        $check = $this->post('/api/v1/products/import', ['file' => $file])->assertOk()->json();
        $this->assertSame(0, Product::count(), 'a dry run wrote a product');
        $this->assertSame(0, StockBatch::count(), 'a dry run wrote stock');

        $this->post('/api/v1/products/import', ['file' => $file, 'commit' => 1]);
        $names = Product::pluck('name')->all();
        if (in_array($formula, $names, true)) {
            // The name was taken as typed: every export must then disarm it.
            $csv = $this->get('/api/v1/products/export')->assertOk()->streamedContent();
            $this->assertStringContainsString('HYPERLINK', $csv);
            $this->assertDoesNotMatchRegularExpression('/(^|,)"?=HYPERLINK/m', $csv, 'the products export carries a live formula cell');
            $this->assertDoesNotMatchRegularExpression('/(^|,)"?\+A1/m', $csv);
            $this->assertDoesNotMatchRegularExpression('/(^|,)"?-Brand/m', $csv);
            $this->assertDoesNotMatchRegularExpression('/(^|,)"?@local/m', $csv);

            $report = $this->get('/api/v1/reports/stock_summary/export?format=csv')->assertOk()->streamedContent();
            $this->assertDoesNotMatchRegularExpression('/(^|,)"?=HYPERLINK/m', $report, 'the stock report export carries a live formula cell');
            $this->assertDoesNotMatchRegularExpression('/(^|,)"?=B1(,|"|$)/m', $report, 'the batch number reaches the report as a formula');
        } else {
            // Or the import refused it: say so in words, on that row.
            $this->assertSame('error', $check['rows'][0]['status']);
            $this->assertNotEmpty($check['rows'][0]['problems']);
        }
    }

    public function test_the_import_refuses_an_unknown_unit_and_a_repeated_product_and_a_dry_run_writes_nothing(): void
    {
        $this->general('Existing Soap');
        $file = $this->csv([
            $this->csvRow(['Name' => 'Bad Unit Tablet', 'Base unit' => 'PILL', 'Barcodes' => '']),
            $this->csvRow(['Name' => 'Bad Pack Tablet', 'Pack unit' => 'CARTON', 'Barcodes' => '']),
            $this->csvRow(['Name' => 'Same Unit Tablet', 'Pack unit' => 'TAB', 'Barcodes' => '']),
            $this->csvRow(['Name' => 'Twice Tablet', 'Barcodes' => '']),
            $this->csvRow(['Name' => 'TWICE  tablet', 'Barcodes' => '']),
            $this->csvRow(['Name' => 'Existing  soap', 'Type' => 'general', 'Pack unit' => '', 'Pack size' => '', 'Base unit' => 'PCS', 'Opening qty' => '', 'Opening cost' => '', 'Batch no' => '', 'Expiry' => '', 'Barcodes' => '']),
            $this->csvRow(['Name' => 'Fine Tablet']),
        ]);

        $result = $this->post('/api/v1/products/import', ['file' => $file])->assertOk()->json();
        $this->assertSame(2, $result['ok']); // Twice Tablet (first time) and Fine Tablet
        $this->assertSame(5, $result['errors']);
        $problems = fn (int $i) => implode(' ', $result['rows'][$i]['problems']);
        $this->assertStringContainsString('Base unit must be', $problems(0));
        $this->assertStringContainsString('Pack unit is not a known unit code', $problems(1));
        $this->assertStringContainsString('Pack unit must differ', $problems(2));
        $this->assertStringContainsString('appears twice', $problems(4));
        $this->assertStringContainsString('already in the shop', $problems(5));

        // Nothing at all was written by the check, and a commit of a file with problems writes nothing either.
        $this->assertSame(1, Product::count());
        $this->assertSame(0, StockBatch::count());
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'products.imported')->count());
        $this->post('/api/v1/products/import', ['file' => $file, 'commit' => 1])->assertStatus(409)->assertJsonPath('code', 'import_has_errors');
        $this->assertSame(1, Product::count());
        $this->assertSame(0, StockBatch::count());
        $this->assertSame(0, InventoryMovement::count());
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'products.imported')->count());

        // A clean file commits once, with its opening stock on the ledger.
        $this->post('/api/v1/products/import', ['file' => $this->csv([$this->csvRow(['Name' => 'Fine Tablet'])]), 'commit' => 1])->assertCreated()->assertJsonPath('imported', 1);
        $this->assertSame(2, Product::count());
        $this->assertSame(200, StockBatch::sole()->qty_sellable);
        $this->assertInvariants();
    }

    // ---- purchases -----------------------------------------------------------------------------------------------

    public function test_confirming_twice_adds_stock_once_and_the_movements_agree_with_every_batch(): void
    {
        $this->actingAs($this->manager);
        $supplier = $this->supplier();
        $medicine = $this->medicine();
        $sugar = $this->general();
        $id = $this->draft($supplier, [$this->medicineLine($medicine), $this->generalLine($sugar, ['free_qty' => 2])])->assertCreated()->json('id');

        $key = (string) Str::uuid();
        $first = $this->confirm($id, ['amount_paise' => 5000, 'method' => 'cash'], $key)->assertOk();
        // Same key: replayed. Fresh key: refused as already confirmed. Neither adds anything.
        $this->confirm($id, ['amount_paise' => 5000, 'method' => 'cash'], $key)->assertOk()->assertHeader('Idempotency-Replayed', 'true');
        $this->confirm($id, ['amount_paise' => 5000, 'method' => 'cash'])->assertStatus(409)->assertJsonPath('code', 'purchase_not_draft');
        $this->confirm($id)->assertStatus(409)->assertJsonPath('code', 'purchase_not_draft');

        $this->assertSame(2, StockBatch::count());
        $this->assertSame(2, InventoryMovement::count());
        $this->assertSame(1, Payment::count());
        $this->assertSame(1, SupplierLedgerEntry::where('type', 'purchase')->count());
        $this->assertSame(1, SupplierLedgerEntry::where('type', 'payment')->count());
        $this->assertSame(1, Purchase::whereNotNull('purchase_no')->count());

        // Each batch holds exactly its line's quantity and its movement says the same.
        foreach (PurchaseItem::where('purchase_id', $id)->get() as $item) {
            $batch = StockBatch::findOrFail($item->batch_id);
            $this->assertSame($item->qty_base, $batch->qty_sellable, "batch {$batch->batch_no} differs from its line");
            $this->assertSame($item->qty_base, (int) InventoryMovement::where('batch_id', $batch->id)->sum('qty_delta'));
            $this->assertSame(1, InventoryMovement::where('batch_id', $batch->id)->count());
            $this->assertSame((string) $item->cost_rate, (string) $batch->cost_rate);
            $this->assertSame($supplier->id, $batch->supplier_id);
        }
        $this->assertSame(110, StockBatch::where('product_id', $medicine->id)->value('qty_sellable'));
        $this->assertSame(12, StockBatch::where('product_id', $sugar->id)->value('qty_sellable'));
        $this->assertSame($first->json('total_paise') - 5000, $supplier->fresh()->balance_paise);
        $this->assertInvariants();
    }

    public function test_a_draft_whose_lines_were_removed_cannot_be_confirmed_and_takes_no_number(): void
    {
        $this->actingAs($this->manager);
        $supplier = $this->supplier();
        $sugar = $this->general();
        $this->draft($supplier, [])->assertStatus(422)->assertJsonValidationErrors(['lines']);
        $this->draft($supplier, [['product_id' => $sugar->id]])->assertStatus(422);

        $id = $this->draft($supplier, [$this->generalLine($sugar)])->assertCreated()->json('id');
        PurchaseItem::where('purchase_id', $id)->delete(); // a draft's lines are not frozen
        $this->confirm($id, ['amount_paise' => 100, 'method' => 'cash'])->assertStatus(409)->assertJsonPath('code', 'purchase_empty');

        $purchase = Purchase::findOrFail($id);
        $this->assertSame('draft', $purchase->status);
        $this->assertNull($purchase->purchase_no);
        $this->assertSame(0, StockBatch::count());
        $this->assertSame(0, Payment::count());
        $this->assertSame(0, SupplierLedgerEntry::count());
        $this->assertSame(0, $supplier->fresh()->balance_paise);

        // The refused confirm did not burn a purchase number.
        [$id2] = $this->confirmedGeneral($supplier);
        $this->assertSame('P26-27/000001', Purchase::findOrFail($id2)->purchase_no);
        $this->assertInvariants();
    }

    public function test_a_medicine_line_without_batch_or_expiry_cannot_be_confirmed_even_if_the_product_became_a_medicine_after_the_draft(): void
    {
        $supplier = $this->supplier();
        // Entered as a general item by mistake, with no batch or expiry on the line.
        $syrup = $this->general('Cough Syrup 100ml');
        $id = $this->draft($supplier, [$this->generalLine($syrup)])->assertCreated()->json('id');

        // Corrected to a medicine before the delivery is confirmed (no stock yet, so the type may change).
        $this->putJson("/api/v1/products/{$syrup->id}", $this->generalData('Cough Syrup 100ml', [
            'type' => 'medical', 'version' => $syrup->version, 'medicine' => ['generic_name' => 'Dextromethorphan'],
        ]))->assertOk()->assertJsonPath('tracks_batch', true)->assertJsonPath('tracks_expiry', true);

        // Fixed 2026-12-25: the confirm re-runs the pricer's batch_required / expiry_required rules against the product as
        // it is now, so a general item corrected to a medicine after the draft never becomes a batch with no expiry.
        $response = $this->confirm($id);
        $response->assertStatus(409);
        $this->assertContains($response->json('code'), ['batch_required', 'expiry_required']);
        $this->assertSame('draft', Purchase::findOrFail($id)->status);
        $this->assertSame(0, StockBatch::where('product_id', $syrup->id)->whereNull('expiry_date')->count(), 'a medicine batch without an expiry was created');
    }

    public function test_a_confirmed_purchase_cannot_be_edited_or_deleted_through_the_api_or_the_models(): void
    {
        $this->actingAs($this->manager);
        $supplier = $this->supplier();
        [$id, $batch, $product] = $this->confirmedGeneral($supplier, ['amount_paise' => 1000, 'method' => 'cash']);
        $purchase = Purchase::findOrFail($id);
        $item = PurchaseItem::where('purchase_id', $id)->firstOrFail();
        $total = $purchase->total_paise;

        $this->putJson("/api/v1/purchases/{$id}", ['supplier_id' => $supplier->id, 'lines' => [$this->generalLine($product, ['qty' => 1])]])->assertStatus(409)->assertJsonPath('code', 'purchase_not_draft');
        $this->putJson("/api/v1/purchases/{$id}", ['supplier_id' => $supplier->id, 'supplier_invoice_no' => 'CHANGED', 'lines' => [$this->generalLine($product)]])->assertStatus(409);
        $this->deleteJson("/api/v1/purchases/{$id}")->assertStatus(409)->assertJsonPath('code', 'purchase_not_draft');
        $this->confirm($id)->assertStatus(409)->assertJsonPath('code', 'purchase_not_draft');

        // Each attempt on a fresh instance: a refused fill leaves the attributes dirty on the old one.
        $this->assertRefusedByModel(fn () => Purchase::findOrFail($id)->update(['total_paise' => 1]), 'changing a confirmed total');
        $this->assertRefusedByModel(fn () => Purchase::findOrFail($id)->update(['supplier_id' => $supplier->id + 1]), 'moving a confirmed purchase to another supplier');
        $this->assertRefusedByModel(fn () => Purchase::findOrFail($id)->update(['received_date' => '2026-01-01']), 'redating a confirmed purchase');
        $this->assertRefusedByModel(fn () => Purchase::findOrFail($id)->delete(), 'deleting a confirmed purchase');
        $this->assertRefusedByModel(fn () => PurchaseItem::findOrFail($item->id)->update(['qty_base' => 1]), 'changing a confirmed line');
        $this->assertRefusedByModel(fn () => PurchaseItem::findOrFail($item->id)->update(['rate_paise' => 1]), 'changing a confirmed rate');
        $this->assertRefusedByModel(fn () => PurchaseItem::findOrFail($item->id)->delete(), 'deleting a confirmed line');
        // The one thing the guard lets through on purpose (the payment cache) is still refused when mixed with a frozen column.
        $this->assertRefusedByModel(fn () => Purchase::findOrFail($id)->update(['paid_paise' => $total, 'total_paise' => $total + 1]), 'changing the total alongside the paid cache');

        $fresh = Purchase::findOrFail($id);
        $this->assertSame(['confirmed', $total, 1000], [$fresh->status, $fresh->total_paise, $fresh->paid_paise]);
        $this->assertSame(10, PurchaseItem::where('purchase_id', $id)->value('qty'));
        $this->assertSame(10, $batch->fresh()->qty_sellable);
        $this->assertSame($total - 1000, $supplier->fresh()->balance_paise);
        $this->assertInvariants();

        // Fixed 2026-12-25: the deleting guard decides on the stored status (getOriginal), like the updating guard, so an
        // instance whose status was set back to draft in memory is still refused.
        $purchase = Purchase::findOrFail($id);
        $purchase->status = Purchase::DRAFT;
        try {
            $purchase->delete();
            $this->fail('A confirmed purchase whose instance says draft was deleted.');
        } catch (LogicException) {
            // the guard held
        } catch (QueryException $e) {
            $this->fail('The model guard let the delete of a confirmed purchase through; only the database stopped it: '.$e->getMessage());
        }
        $this->assertDatabaseHas('purchases', ['id' => $id, 'status' => 'confirmed']);
    }

    public function test_a_purchase_cannot_be_cancelled_once_part_of_its_stock_was_sold(): void
    {
        $supplier = $this->supplier();
        [$id, $batch, $product] = $this->confirmedGeneral($supplier, ['amount_paise' => 10000, 'method' => 'cash']);
        $balance = $supplier->fresh()->balance_paise;

        // A real sale of one piece from that batch.
        $this->postJson('/api/v1/sales', ['ulid' => (string) Str::ulid(), 'lines' => [['product_id' => $product->id, 'qty' => 1]], 'payments' => [['method' => 'cash', 'amount_paise' => 4800]]])->assertCreated();
        $this->assertSame(9, $batch->fresh()->qty_sellable);

        $this->cancel($id, 'Wrong supplier')->assertStatus(409)->assertJsonPath('code', 'purchase_stock_moved');
        $this->assertSame('confirmed', Purchase::findOrFail($id)->status);
        $this->assertSame(9, $batch->fresh()->qty_sellable);
        $this->assertSame($balance, $supplier->fresh()->balance_paise);
        $this->assertSame(0, Payment::where('direction', 'in')->where('party_id', $supplier->id)->count());
        $this->assertSame(0, SupplierLedgerEntry::where('type', 'reversal')->count());
        $this->assertSame(0, InventoryMovement::where('type', 'purchase_cancel')->count());

        // Even after the stock is counted back to the delivered quantity, the batch has history: still no cancel.
        $this->adjust($batch, ['action' => 'count_correction', 'qty' => 10, 'note' => 'Found the sold one back on the shelf'])->assertCreated();
        $this->cancel($id, 'Try again')->assertStatus(409)->assertJsonPath('code', 'purchase_stock_moved');
        $this->assertInvariants();
    }

    // ---- supplier payments ----------------------------------------------------------------------------------------

    public function test_supplier_payment_refuses_more_than_due_a_cancelled_purchase_a_missing_or_reused_key_and_a_foreign_supplier(): void
    {
        $this->actingAs($this->manager);
        $supplier = $this->supplier();
        $other = $this->supplier();
        [$id] = $this->confirmedGeneral($supplier, ['amount_paise' => 2000, 'method' => 'cash']); // Rs 420 total, Rs 400 left
        [$cancelled] = $this->confirmedGeneral($supplier);
        $this->cancel($cancelled)->assertOk();
        [, , $foreign] = $this->otherShop();

        $this->pay($supplier, 40001, $id)->assertStatus(409)->assertJsonPath('code', 'overpaid')->assertJsonPath('due_paise', 40000);
        $this->pay($supplier, 100, $cancelled)->assertStatus(409)->assertJsonPath('code', 'purchase_not_payable');
        $this->postJson("/api/v1/suppliers/{$supplier->id}/payments", ['amount_paise' => 100, 'method' => 'cash'])->assertStatus(400)->assertJsonPath('code', 'idempotency_key_missing');
        $this->pay($foreign, 100)->assertNotFound();
        $this->keyedPost((string) Str::uuid(), "/api/v1/suppliers/{$foreign->id}/payments", ['amount_paise' => 100, 'method' => 'cash', 'purchase_id' => $id])->assertNotFound();
        $this->assertSame(0, Payment::where('party_id', $foreign->id)->count());
        $this->assertSame(40000, $supplier->fresh()->balance_paise);

        // A reused key replays the first answer and pays once; the same key on another request is refused.
        $key = 'pay-'.Str::random(8);
        $this->pay($supplier, 15000, $id, $key)->assertCreated()->assertJsonPath('balance_paise', 25000);
        $this->pay($supplier, 15000, $id, $key)->assertCreated()->assertHeader('Idempotency-Replayed', 'true')->assertJsonPath('balance_paise', 25000);
        $this->pay($supplier, 99, null, $key)->assertCreated()->assertHeader('Idempotency-Replayed', 'true'); // same path: the first answer, not a new payment
        $this->pay($other, 100, null, $key)->assertStatus(422)->assertJsonPath('code', 'idempotency_key_reused');
        $this->assertSame(1, Payment::where('direction', 'out')->where('party_id', $supplier->id)->where('amount_paise', 15000)->count());
        $this->assertSame(2, Payment::where('direction', 'out')->where('party_id', $supplier->id)->where('payable_id', $id)->count()); // paid at confirm + this one
        $this->assertSame(0, Payment::where('party_id', $other->id)->count());
        $this->assertSame(25000, $supplier->fresh()->balance_paise);
        $this->assertSame(17000, Purchase::findOrFail($id)->paid_paise);
        // Exactly what is left closes it; one paisa more does not.
        $this->pay($supplier, 25000, $id)->assertCreated()->assertJsonPath('balance_paise', 0);
        $this->pay($supplier, 1, $id)->assertStatus(409)->assertJsonPath('code', 'overpaid')->assertJsonPath('due_paise', 0);
        $this->assertInvariants();
    }

    // ---- purchase returns -----------------------------------------------------------------------------------------

    public function test_a_return_refuses_more_than_the_batch_holds_and_another_suppliers_batch(): void
    {
        $this->actingAs($this->manager);
        $seller = $this->supplier();
        $other = $this->supplier();
        [, $batch] = $this->confirmedGeneral($seller);
        [$stranger, , $foreignSupplier, , $foreignBatch] = $this->otherShop();

        $this->returnToSupplier($seller, [['batch_id' => $batch->id, 'bucket' => 'sellable', 'qty_base' => 11]])->assertStatus(409)->assertJsonPath('code', 'insufficient_stock')->assertJsonPath('available', 10);
        $this->returnToSupplier($seller, [['batch_id' => $batch->id, 'bucket' => 'unsellable', 'qty_base' => 1]])->assertStatus(409)->assertJsonPath('code', 'insufficient_stock')->assertJsonPath('available', 0);
        $this->returnToSupplier($seller, [
            ['batch_id' => $batch->id, 'bucket' => 'sellable', 'qty_base' => 5],
            ['batch_id' => $batch->id, 'bucket' => 'sellable', 'qty_base' => 6],
        ])->assertStatus(409)->assertJsonPath('code', 'insufficient_stock');
        $this->returnToSupplier($other, [['batch_id' => $batch->id, 'bucket' => 'sellable', 'qty_base' => 1]])->assertStatus(409)->assertJsonPath('code', 'batch_not_from_supplier');
        $this->returnToSupplier($seller, [['batch_id' => $foreignBatch->id, 'bucket' => 'sellable', 'qty_base' => 1]])->assertStatus(409)->assertJsonPath('code', 'batch_missing');
        $this->returnToSupplier($foreignSupplier, [['batch_id' => $batch->id, 'bucket' => 'sellable', 'qty_base' => 1]])->assertNotFound();
        $this->returnToSupplier($seller, [['batch_id' => 999999, 'bucket' => 'sellable', 'qty_base' => 1]])->assertStatus(409)->assertJsonPath('code', 'batch_missing');

        $this->assertSame(0, PurchaseReturn::count());
        $this->assertSame(0, InventoryMovement::where('type', 'purchase_return')->count());
        $this->assertSame(10, $batch->fresh()->qty_sellable);
        $this->assertSame(10, $foreignBatch->fresh()->qty_sellable);
        $this->assertSame(42000, $seller->fresh()->balance_paise);
        $this->assertSame(0, $other->fresh()->balance_paise);

        // The stranger cannot pull our batch into their return either.
        $this->actingAs($stranger);
        $this->keyedPost((string) Str::uuid(), '/api/v1/purchase-returns', ['supplier_id' => $foreignSupplier->id, 'reason' => 'Take it', 'settlement' => 'reduce_balance', 'lines' => [['batch_id' => $batch->id, 'bucket' => 'sellable', 'qty_base' => 1]]])
            ->assertStatus(409)->assertJsonPath('code', 'batch_missing');
        $this->assertSame(10, $batch->fresh()->qty_sellable);
        $this->assertInvariants();
    }

    public function test_a_return_that_reduces_dues_when_nothing_is_due_leaves_the_supplier_owing_the_shop(): void
    {
        $this->actingAs($this->manager);
        $supplier = $this->supplier();
        [$id, $batch] = $this->confirmedGeneral($supplier, ['amount_paise' => 42000, 'method' => 'cash']); // paid in full
        $this->assertSame(0, $supplier->fresh()->balance_paise);

        // 2 × Rs 40 + 5% = Rs 84 comes off a balance that is already nothing.
        $this->returnToSupplier($supplier, [['batch_id' => $batch->id, 'bucket' => 'sellable', 'qty_base' => 2]])->assertCreated()->assertJsonPath('totals.total_paise', 8400)->assertJsonPath('supplier.balance_paise', -8400);
        $this->assertSame(-8400, $supplier->fresh()->balance_paise);
        $this->assertSame(8, $batch->fresh()->qty_sellable);
        $this->assertSame(-8400, SupplierLedgerEntry::where('supplier_id', $supplier->id)->orderByDesc('id')->value('balance_after_paise'));
        // The purchase itself still reads as fully paid; the supplier is not among those the shop owes.
        $this->assertSame(42000, Purchase::findOrFail($id)->paid_paise);
        $this->getJson('/api/v1/suppliers?owing=1')->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('total_owed_paise', 0);
        $this->getJson("/api/v1/suppliers/{$supplier->id}")->assertOk()->assertJsonPath('balance_paise', -8400)->assertJsonPath('entries.0.type', 'return');
        // The next purchase nets the credit off.
        [$id2] = $this->confirmedGeneral($supplier);
        $this->assertSame(42000 - 8400, $supplier->fresh()->balance_paise);
        $this->assertNotNull($id2);
        $this->assertInvariants();
    }

    public function test_supplier_balance_equals_purchases_less_payments_less_debit_notes_after_a_long_sequence(): void
    {
        $this->actingAs($this->manager);
        $supplier = $this->supplier(['opening_balance_paise' => 10000]);
        [$p1, $batch1] = $this->confirmedGeneral($supplier, ['amount_paise' => 20000, 'method' => 'cash']);
        [$p2] = $this->confirmedGeneral($supplier, ['amount_paise' => 5000, 'method' => 'upi']);
        $this->pay($supplier, 10000)->assertCreated(); // on account
        $this->returnToSupplier($supplier, [['batch_id' => $batch1->id, 'bucket' => 'sellable', 'qty_base' => 2]])->assertCreated(); // Rs 84 off the dues
        $this->returnToSupplier($supplier, [['batch_id' => $batch1->id, 'bucket' => 'sellable', 'qty_base' => 1]], ['settlement' => 'refund_received', 'refund_method' => 'cash'])->assertCreated(); // Rs 42 cash back, dues untouched
        $this->cancel($p2)->assertOk(); // Rs 420 reversed and the Rs 50 paid comes back

        $supplier->refresh();
        $this->assertSame(10000 + 42000 - 20000 - 10000 - 8400, $supplier->balance_paise);

        // The same figure from the documents themselves.
        $purchases = (int) Purchase::where('supplier_id', $supplier->id)->where('status', Purchase::CONFIRMED)->sum('total_paise');
        $paidOut = (int) Payment::where('party_id', $supplier->id)->where('direction', 'out')->sum('amount_paise');
        $purchaseMorph = (new Purchase)->getMorphClass();
        $paidBack = (int) Payment::where('party_id', $supplier->id)->where('direction', 'in')->where('payable_type', $purchaseMorph)->sum('amount_paise');
        $debitNotes = (int) PurchaseReturn::where('supplier_id', $supplier->id)->where('settlement', 'reduce_balance')->sum('total_paise');
        $this->assertSame(10000 + $purchases - $paidOut + $paidBack - $debitNotes, $supplier->balance_paise);
        $this->assertSame($supplier->balance_paise, SupplierLedgerEntry::where('supplier_id', $supplier->id)->orderByDesc('id')->value('balance_after_paise'));
        $this->assertSame(42000 - 20000, Purchase::findOrFail($p1)->total_paise - Purchase::findOrFail($p1)->paid_paise);
        $this->assertSame(7, $batch1->fresh()->qty_sellable);
        $this->assertSame(0, StockBatch::where('product_id', Purchase::findOrFail($p2)->items()->value('product_id'))->value('qty_sellable'));
        $this->assertInvariants();
    }

    // ---- permissions -----------------------------------------------------------------------------------------------

    public function test_a_cashier_never_sees_cost_and_is_refused_on_the_cost_bearing_routes(): void
    {
        $supplier = $this->supplier();
        [, $batch, $product] = $this->confirmedGeneral($supplier);
        $medicine = $this->medicine();
        $this->medicineStock($medicine, 5, 'B1', '2027-01');

        $this->actingAs($this->userWithRole(RoleName::Cashier));
        $this->getJson("/api/v1/products/{$product->id}")->assertOk()
            ->assertJsonPath('batches.0.batch_no', $batch->batch_no)
            ->assertJsonMissingPath('batches.0.cost_paise')->assertJsonMissingPath('batches.0.value_paise')->assertJsonMissingPath('batches.0.cost_rate');
        $this->getJson('/api/v1/stock/batches?status=expiring&days=60')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonMissingPath('data.0.cost_paise')->assertJsonMissingPath('data.0.value_paise')->assertJsonMissingPath('data.0.cost_rate');
        $this->getJson('/api/v1/stock/summary')->assertOk()->assertJsonMissingPath('stock_value_paise')->assertJsonMissingPath('ledger_mismatches');
        $this->getJson("/api/v1/products/{$product->id}/movements")->assertOk()->assertJsonMissingPath('data.0.cost_rate');
        $this->assertStringNotContainsString('cost', strtolower(json_encode($this->getJson("/api/v1/products/{$product->id}")->json())));

        // Routes whose rows carry the cost are closed altogether.
        $this->getJson('/api/v1/purchase-returns/lots')->assertForbidden();
        $this->getJson('/api/v1/purchases')->assertForbidden();
        $this->getJson('/api/v1/suppliers')->assertForbidden();
        $this->getJson('/api/v1/products/prices')->assertForbidden();
        $this->getJson('/api/v1/stock/count')->assertForbidden();
        $this->get('/api/v1/reports/stock_summary/export?format=csv')->assertForbidden();
        $this->get('/api/v1/reports/purchases/export?format=csv')->assertForbidden();
        $this->get('/api/v1/products/import/template')->assertForbidden();
        $this->post('/api/v1/products/import', ['file' => $this->csv([$this->csvRow()])])->assertForbidden();

        // The product list as a file is for whoever manages products or reads reports, not a counter login.
        $this->get('/api/v1/products/export')->assertForbidden();
    }

    public function test_labels_name_only_this_shops_products_and_carry_prices_but_never_cost(): void
    {
        $medicine = $this->medicine();
        $this->medicineStock($medicine, 5, 'B1', '2028-05');
        $empty = $this->medicineStock($medicine, 1, 'GONE', '2028-05');
        $this->adjust($empty, ['action' => 'write_off_damage', 'qty' => 10, 'note' => 'Broken strip'])->assertCreated();
        [, $foreign] = $this->otherShop();

        $this->getJson("/api/v1/products/labels?ids[]={$medicine->id}&ids[]={$foreign->id}&ids[]=999999")->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $medicine->id)
            ->assertJsonPath('data.0.mrp_paise', 3000)
            ->assertJsonPath('data.0.pricing_unit', 'STRIP')
            ->assertJsonCount(1, 'data.0.batches') // the emptied batch is not offered for a sticker
            ->assertJsonPath('data.0.batches.0.batch_no', 'B1')
            ->assertJsonPath('data.0.batches.0.expiry_date', '2028-05-31')
            ->assertJsonMissingPath('data.0.batches.0.cost_rate')
            ->assertJsonMissingPath('data.0.batches.0.cost_paise');
        $this->getJson('/api/v1/products/labels')->assertStatus(422);
        $this->getJson('/api/v1/products/labels?ids[]=abc')->assertStatus(422);
        $this->getJson('/api/v1/products/labels?'.http_build_query(['ids' => range(1, 201)]))->assertStatus(422);

        // A shop barcode for a label may only be made by a product manager, and only for this shop's product.
        $this->postJson("/api/v1/products/{$foreign->id}/barcode")->assertNotFound();
        $this->actingAs($this->userWithRole(RoleName::Cashier));
        $this->postJson("/api/v1/products/{$medicine->id}/barcode")->assertForbidden();
        $this->getJson("/api/v1/products/labels?ids[]={$medicine->id}")->assertOk()->assertJsonCount(1, 'data')->assertJsonMissingPath('data.0.batches.0.cost_rate');
        $this->assertSame(0, DB::table('product_barcodes')->count());
    }
}
