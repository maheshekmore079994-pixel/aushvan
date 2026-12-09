<?php

namespace Tests\Feature;

use App\Actions\AddOpeningStock;
use App\Actions\SaveProduct;
use App\Enums\RoleName;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** "What to order" (F9): low and out-of-stock products grouped by the supplier they were last bought from. */
class PurchaseSuggestionsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->userWithRole(RoleName::Owner);
        (new ReferenceDataSeeder)->run();
        $this->actingAs($this->owner);
    }

    private function medicine(string $name, int $minStock = 0): Product
    {
        return app(SaveProduct::class)->handle($this->owner, [
            'type' => 'medical', 'name' => $name, 'hsn_code' => '3004', 'tax_rate_id' => TaxRate::where('name', 'GST 5%')->value('id'),
            'base_unit_id' => Unit::where('code', 'TAB')->value('id'), 'pack_unit_id' => Unit::where('code', 'STRIP')->value('id'), 'pack_size' => 10,
            'allow_loose_sale' => true, 'mrp_paise' => 3000, 'selling_price_paise' => 3000, 'min_stock' => $minStock,
            'medicine' => ['generic_name' => 'Paracetamol'],
        ]);
    }

    private function supplier(string $name): Supplier
    {
        return Supplier::findOrFail($this->postJson('/api/v1/suppliers', ['name' => $name, 'mobile' => '9822000001'])->assertCreated()->json('id'));
    }

    private function buy(Supplier $supplier, Product $product, int $strips, int $ratePaise): void
    {
        $id = $this->postJson('/api/v1/purchases', [
            'supplier_id' => $supplier->id, 'supplier_invoice_no' => 'INV-'.Str::random(5), 'invoice_date' => '2026-11-26',
            'lines' => [['product_id' => $product->id, 'unit' => 'pack', 'qty' => $strips, 'rate_paise' => $ratePaise, 'batch_no' => 'B'.Str::random(3), 'expiry_month' => '2028-05', 'mrp_paise' => 3000]],
        ])->assertCreated()->json('id');
        $this->postJson("/api/v1/purchases/{$id}/confirm", [], ['Idempotency-Key' => (string) Str::uuid()])->assertOk();
    }

    public function test_low_and_out_products_are_grouped_by_last_supplier_with_the_last_rate(): void
    {
        $mahalaxmi = $this->supplier('Mahalaxmi Pharma');
        $jay = $this->supplier('Jay Agencies');

        $low = $this->medicine('Crocin 500', minStock: 5); // minimum 5 strips = 50 tablets
        $this->buy($mahalaxmi, $low, 2, 2000);             // 20 tablets in stock: low; last rate ₹20 / strip from Mahalaxmi
        $this->buy($jay, $low, 1, 2100);                   // bought again later from Jay at ₹21: Jay is "last"
        $out = $this->medicine('Dolo 650');                // never bought, nothing in stock: out, no supplier
        $fine = $this->medicine('Azee 500', minStock: 1);
        app(AddOpeningStock::class)->handle($this->owner, $fine, [['qty' => 5, 'cost_paise' => 1000, 'batch_no' => 'OK1', 'expiry_date' => '2028-05-31']]);

        $answer = $this->getJson('/api/v1/purchases/suggestions')->assertOk()->json();

        $this->assertSame(2, $answer['count']);
        $this->assertCount(2, $answer['groups']);
        [$first, $second] = $answer['groups'];
        $this->assertSame('Jay Agencies', $first['supplier']['name']);
        $this->assertCount(1, $first['lines']);
        $this->assertSame('Crocin 500', $first['lines'][0]['name']);
        $this->assertSame(30, $first['lines'][0]['stock_qty']);
        $this->assertSame(50, $first['lines'][0]['min_stock_qty']);
        $this->assertSame(2100, $first['lines'][0]['last_rate_paise']);
        $this->assertSame(7, $first['lines'][0]['suggested_qty']); // (2 × 50 − 30) / 10
        $this->assertNull($second['supplier']);
        $this->assertSame('Dolo 650', $second['lines'][0]['name']);
        $this->assertSame(1, $second['lines'][0]['suggested_qty']); // at least one pack
        $this->assertNull($second['lines'][0]['last_rate_paise']);
        $names = collect($answer['groups'])->flatMap(fn ($g) => collect($g['lines'])->pluck('name'));
        $this->assertFalse($names->contains('Azee 500'));
    }

    public function test_pickers_get_every_supplier_not_a_page_of_25(): void
    {
        foreach (range(1, 27) as $i) {
            $this->supplier(sprintf('Supplier %02d', $i));
        }
        $this->assertCount(25, $this->getJson('/api/v1/suppliers')->assertOk()->json('data'));
        $all = $this->getJson('/api/v1/suppliers?all=1')->assertOk()->json();
        $this->assertCount(27, $all['data']);
        $this->assertSame(27, $all['meta']['total']);
    }

    public function test_suggestions_need_the_purchases_permission(): void
    {
        $cashier = $this->userWithRole(RoleName::Cashier);
        $this->actingAs($cashier)->getJson('/api/v1/purchases/suggestions')->assertForbidden();
    }
}
