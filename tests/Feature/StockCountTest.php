<?php

namespace Tests\Feature;

use App\Actions\SaveProduct;
use App\Domain\Inventory\StockLedger;
use App\Enums\RoleName;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\StockBatch;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** The shelf-count screen: a sheet of batches and one request that corrects every difference. */
class StockCountTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private int $key = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-09 10:00', 'Asia/Kolkata'));
        $this->owner = $this->userWithRole(RoleName::Owner);
        (new ReferenceDataSeeder)->run();
        $this->actingAs($this->owner);
    }

    private function headers(): array
    {
        return ['Idempotency-Key' => 'count-'.(++$this->key)];
    }

    private function medicine(string $name): Product
    {
        return app(SaveProduct::class)->handle($this->owner, [
            'type' => 'medical', 'name' => $name, 'tax_rate_id' => TaxRate::where('name', 'GST 5%')->value('id'),
            'base_unit_id' => Unit::where('code', 'TAB')->value('id'), 'pack_unit_id' => Unit::where('code', 'STRIP')->value('id'), 'pack_size' => 10,
            'allow_loose_sale' => true, 'mrp_paise' => 3000, 'selling_price_paise' => 3000, 'medicine' => ['generic_name' => 'Paracetamol'],
        ]);
    }

    private function stock(Product $product, int $strips, string $batch, string $expiry): StockBatch
    {
        $this->postJson("/api/v1/products/{$product->id}/opening-stock", ['items' => [['qty' => $strips, 'cost_paise' => 2000, 'batch_no' => $batch, 'expiry_month' => $expiry]]], $this->headers())->assertCreated();

        return StockBatch::where('product_id', $product->id)->where('batch_no', $batch)->firstOrFail();
    }

    public function test_sheet_lists_batches_with_stock_and_a_count_corrects_every_difference_at_once(): void
    {
        $crocin = $this->medicine('Crocin 500');
        $b1 = $this->stock($crocin, 10, 'B1', '2028-05');
        $b2 = $this->stock($crocin, 5, 'B2', '2027-01');
        $dolo = $this->medicine('Dolo 650');
        $d1 = $this->stock($dolo, 2, 'D1', '2028-01');
        $this->medicine('Never stocked');

        $sheet = $this->getJson('/api/v1/stock/count?search=cro')->assertOk()->json();
        $this->assertCount(1, $sheet['data']);
        $this->assertSame(['B2', 'B1'], collect($sheet['data'][0]['batches'])->pluck('batch_no')->all()); // soonest expiry first
        $this->assertSame(50, $sheet['data'][0]['batches'][0]['qty_sellable']);
        $all = $this->getJson('/api/v1/stock/count')->assertOk()->json();
        $this->assertSame(['Crocin 500', 'Dolo 650'], collect($all['data'])->pluck('name')->all()); // nothing to count on an empty product

        $this->postJson('/api/v1/stock/count', [
            'note' => 'December count',
            'items' => [
                ['batch_id' => $b1->id, 'counted_qty' => 95],  // 5 tablets short
                ['batch_id' => $b2->id, 'counted_qty' => 50],  // matches
                ['batch_id' => $d1->id, 'counted_qty' => 23],  // 3 found extra
            ],
        ], $this->headers())->assertCreated()->assertJson(['changed' => 2, 'unchanged' => 1]);

        $this->assertSame(95, $b1->fresh()->qty_sellable);
        $this->assertSame(50, $b2->fresh()->qty_sellable);
        $this->assertSame(23, $d1->fresh()->qty_sellable);
        $this->assertSame([-5, 3], InventoryMovement::where('type', 'adjustment')->orderBy('id')->pluck('qty_delta')->all());
        $this->assertSame([], app(StockLedger::class)->findMismatches());
        $this->assertDatabaseHas('audit_logs', ['action' => 'stock.counted']);
    }

    public function test_a_count_is_all_or_nothing_and_cannot_count_expired_stock_up(): void
    {
        $crocin = $this->medicine('Crocin 500');
        $good = $this->stock($crocin, 10, 'B1', '2028-05');
        // Stock that was fine when received and has since expired: the count may only bring it down.
        Carbon::setTestNow(Carbon::parse('2026-01-05 10:00', 'Asia/Kolkata'));
        $old = $this->stock($crocin, 2, 'OLD', '2026-01');
        Carbon::setTestNow(Carbon::parse('2026-12-09 10:00', 'Asia/Kolkata'));

        $this->postJson('/api/v1/stock/count', [
            'note' => 'December count',
            'items' => [['batch_id' => $good->id, 'counted_qty' => 90], ['batch_id' => $old->id, 'counted_qty' => 25]],
        ], $this->headers())->assertStatus(409)->assertJson(['code' => 'already_expired', 'line' => 1, 'batch_id' => $old->id]);
        $this->assertSame(100, $good->fresh()->qty_sellable); // the good batch was rolled back too

        // Counting the expired batch down is fine.
        $this->postJson('/api/v1/stock/count', ['note' => 'December count', 'items' => [['batch_id' => $old->id, 'counted_qty' => 0]]], $this->headers())
            ->assertCreated()->assertJson(['changed' => 1]);
        $this->assertSame(0, $old->fresh()->qty_sellable);

        // Validation and permissions.
        $this->postJson('/api/v1/stock/count', ['note' => 'x', 'items' => [['batch_id' => $good->id, 'counted_qty' => 1]]], $this->headers())->assertStatus(422)->assertJsonValidationErrors(['note']);
        $this->postJson('/api/v1/stock/count', ['note' => 'Count', 'items' => [['batch_id' => 999999, 'counted_qty' => 1]]], $this->headers())->assertNotFound();
        $this->postJson('/api/v1/stock/count', ['note' => 'Count', 'items' => [['batch_id' => $good->id, 'counted_qty' => 1]]])->assertStatus(400);
        $cashier = $this->userWithRole(RoleName::Cashier);
        $this->actingAs($cashier)->getJson('/api/v1/stock/count')->assertForbidden();
        $this->actingAs($cashier)->postJson('/api/v1/stock/count', ['note' => 'Count', 'items' => [['batch_id' => $good->id, 'counted_qty' => 1]]], $this->headers())->assertForbidden();
    }
}
