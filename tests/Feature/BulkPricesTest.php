<?php

namespace Tests\Feature;

use App\Actions\SaveProduct;
use App\Enums\RoleName;
use App\Models\Product;
use App\Models\StockBatch;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The bulk price screen: a sheet of current prices and one all-or-nothing update with price history. */
class BulkPricesTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private int $key = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->userWithRole(RoleName::Owner);
        (new ReferenceDataSeeder)->run();
        $this->actingAs($this->owner);
    }

    private function headers(): array
    {
        return ['Idempotency-Key' => 'price-'.(++$this->key)];
    }

    private function product(string $name, string $type, int $mrp, int $selling): Product
    {
        $data = [
            'type' => $type, 'name' => $name, 'tax_rate_id' => TaxRate::where('name', 'GST 5%')->value('id'),
            'mrp_paise' => $mrp, 'selling_price_paise' => $selling,
        ];
        $data += $type === 'medical'
            ? ['base_unit_id' => Unit::where('code', 'TAB')->value('id'), 'pack_unit_id' => Unit::where('code', 'STRIP')->value('id'), 'pack_size' => 10, 'allow_loose_sale' => true, 'medicine' => ['generic_name' => 'Paracetamol']]
            : ['base_unit_id' => Unit::where('code', 'PCS')->value('id')];

        return app(SaveProduct::class)->handle($this->owner, $data);
    }

    private function stock(Product $product, int $qty, string $batch, int $mrp, int $selling): StockBatch
    {
        $this->postJson("/api/v1/products/{$product->id}/opening-stock", ['items' => [['qty' => $qty, 'cost_paise' => 1000, 'batch_no' => $batch, 'expiry_month' => '2028-05', 'mrp_paise' => $mrp, 'selling_price_paise' => $selling]]], $this->headers())->assertCreated();

        return StockBatch::where('product_id', $product->id)->where('batch_no', $batch)->firstOrFail();
    }

    public function test_sheet_shows_batch_prices_and_an_update_changes_products_batches_and_history_together(): void
    {
        $crocin = $this->product('Crocin 500', 'medical', 3000, 3000);
        $b1 = $this->stock($crocin, 5, 'B1', 3000, 3000);
        $b2 = $this->stock($crocin, 5, 'B2', 3200, 2900);
        $empty = $this->stock($crocin, 1, 'B3', 3000, 2500);
        DB::table('stock_batches')->where('id', $empty->id)->update(['qty_sellable' => 0]); // sold out: not in the sheet, not repriced
        $soap = $this->product('Lux soap', 'general', 4000, 3800);

        $sheet = $this->getJson('/api/v1/products/prices?search=cro')->assertOk()->json();
        $this->assertCount(1, $sheet['data']);
        $this->assertSame(['batch_count' => 2, 'min' => 2900, 'max' => 3000], ['batch_count' => $sheet['data'][0]['batch_count'], 'min' => $sheet['data'][0]['batch_price_min_paise'], 'max' => $sheet['data'][0]['batch_price_max_paise']]);
        $this->assertSame(100, $sheet['data'][0]['stock_qty']);

        $this->postJson('/api/v1/products/prices', [
            'apply_to_stock' => true,
            'note' => 'New rate list',
            'items' => [
                ['id' => $crocin->id, 'version' => $crocin->version, 'mrp_paise' => 3500, 'selling_price_paise' => 3300],
                ['id' => $soap->id, 'version' => $soap->version, 'mrp_paise' => 4000, 'selling_price_paise' => 3800], // unchanged
            ],
        ], $this->headers())->assertCreated()->assertJson(['updated' => 1, 'unchanged' => 1, 'batches_updated' => 2]);

        $crocin->refresh();
        $this->assertSame([3500, 3300, 2], [$crocin->mrp_paise, $crocin->selling_price_paise, $crocin->version]);
        $this->assertSame([3500, 3300], [$b1->fresh()->mrp_paise, $b1->fresh()->selling_price_paise]);
        $this->assertSame([3500, 3300], [$b2->fresh()->mrp_paise, $b2->fresh()->selling_price_paise]);
        $this->assertSame([3000, 2500], [$empty->fresh()->mrp_paise, $empty->fresh()->selling_price_paise]);
        $history = DB::table('product_price_history')->where('source', 'bulk_price')->get();
        $this->assertSame(2, $history->whereNull('batch_id')->count()); // mrp + selling on the product
        $this->assertSame(4, $history->whereNotNull('batch_id')->count()); // two fields on two batches
        $this->assertDatabaseHas('audit_logs', ['action' => 'products.prices_updated', 'reason' => 'New rate list']);

        // The sale screen now charges the new batch price.
        $this->assertSame(3300, StockBatch::where('product_id', $crocin->id)->where('qty_sellable', '>', 0)->min('selling_price_paise'));
    }

    public function test_an_update_is_all_or_nothing_and_respects_mrp_versions_and_permissions(): void
    {
        $crocin = $this->product('Crocin 500', 'medical', 3000, 3000);
        $this->stock($crocin, 5, 'B1', 3000, 3000);
        $soap = $this->product('Lux soap', 'general', 4000, 3800);

        // Selling above MRP on the second line: nothing changes, the line is named.
        $this->postJson('/api/v1/products/prices', ['apply_to_stock' => false, 'items' => [
            ['id' => $crocin->id, 'version' => 1, 'mrp_paise' => 3000, 'selling_price_paise' => 2800],
            ['id' => $soap->id, 'version' => 1, 'mrp_paise' => 4000, 'selling_price_paise' => 4100],
        ]], $this->headers())->assertStatus(409)->assertJson(['code' => 'price_above_mrp', 'line' => 1, 'product_id' => $soap->id]);
        $this->assertSame(3000, $crocin->fresh()->selling_price_paise);

        // A batch keeps its printed MRP when none is typed; the new selling price must fit under it.
        $this->postJson('/api/v1/products/prices', ['apply_to_stock' => true, 'items' => [
            ['id' => $crocin->id, 'version' => 1, 'mrp_paise' => 0, 'selling_price_paise' => 3100],
        ]], $this->headers())->assertStatus(409)->assertJson(['code' => 'price_above_mrp', 'line' => 0]);

        // Without the stock option the sold batches keep their price.
        $this->postJson('/api/v1/products/prices', ['apply_to_stock' => false, 'items' => [
            ['id' => $crocin->id, 'version' => 1, 'mrp_paise' => 3000, 'selling_price_paise' => 2800],
        ]], $this->headers())->assertCreated()->assertJson(['updated' => 1, 'batches_updated' => 0]);
        $this->assertSame(3000, StockBatch::where('product_id', $crocin->id)->value('selling_price_paise'));

        // Stale version (someone else saved the product meanwhile).
        $this->postJson('/api/v1/products/prices', ['apply_to_stock' => false, 'items' => [
            ['id' => $crocin->id, 'version' => 1, 'mrp_paise' => 3000, 'selling_price_paise' => 2700],
        ]], $this->headers())->assertStatus(409)->assertJson(['code' => 'stale_version', 'line' => 0]);

        // Validation, idempotency, other shop.
        $this->postJson('/api/v1/products/prices', ['apply_to_stock' => false, 'items' => [['id' => $crocin->id, 'version' => 2, 'mrp_paise' => 3000, 'selling_price_paise' => 0]]], $this->headers())->assertStatus(422);
        $this->postJson('/api/v1/products/prices', ['apply_to_stock' => false, 'items' => [['id' => $crocin->id, 'version' => 2, 'mrp_paise' => 3000, 'selling_price_paise' => 2700]]])->assertStatus(400);
        $this->postJson('/api/v1/products/prices', ['apply_to_stock' => false, 'items' => [['id' => 999999, 'version' => 1, 'mrp_paise' => 3000, 'selling_price_paise' => 2700]]], $this->headers())->assertStatus(409)->assertJson(['code' => 'product_not_found']);

        // A pharmacist (medicines.manage, not products.manage) sees and changes medicines only.
        $pharmacist = $this->userWithRole(RoleName::Pharmacist);
        $this->actingAs($pharmacist);
        $this->assertSame(['Crocin 500'], collect($this->getJson('/api/v1/products/prices')->assertOk()->json('data'))->pluck('name')->all());
        $this->postJson('/api/v1/products/prices', ['apply_to_stock' => false, 'items' => [['id' => $soap->id, 'version' => 1, 'mrp_paise' => 4000, 'selling_price_paise' => 3500]]], $this->headers())->assertForbidden();
        $this->postJson('/api/v1/products/prices', ['apply_to_stock' => false, 'items' => [['id' => $crocin->id, 'version' => 2, 'mrp_paise' => 3000, 'selling_price_paise' => 2700]]], $this->headers())->assertCreated();
        $this->assertSame(3800, $soap->fresh()->selling_price_paise);

        $cashier = $this->userWithRole(RoleName::Cashier);
        $this->actingAs($cashier)->getJson('/api/v1/products/prices')->assertForbidden();
    }
}
