<?php

namespace Tests\Feature;

use App\Actions\SaveProduct;
use App\Domain\Catalog\ProductImporter;
use App\Enums\RoleName;
use App\Models\Product;
use App\Models\StockBatch;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** CSV product import: template, dry run, all-or-nothing import (PRD C, "CSV import with template and dry run"). */
class ProductImportTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-09 10:00', 'Asia/Kolkata'));
        $this->owner = $this->userWithRole(RoleName::Owner);
        $this->actingAs($this->owner);
    }

    /** @param list<list<string>> $rows */
    private function csv(array $rows, ?array $header = null): UploadedFile
    {
        $out = fopen('php://memory', 'w+');
        fputcsv($out, $header ?? ProductImporter::COLUMNS);
        foreach ($rows as $row) {
            fputcsv($out, $row);
        }
        rewind($out);

        return UploadedFile::fake()->createWithContent('products.csv', stream_get_contents($out));
    }

    private function row(array $overrides = []): array
    {
        $cells = array_combine(ProductImporter::COLUMNS, ProductImporter::EXAMPLE_ROWS[0]);

        return array_values(array_merge($cells, $overrides));
    }

    public function test_the_template_has_the_columns_and_examples(): void
    {
        $response = $this->get('/api/v1/products/import/template')->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $lines = explode("\n", trim($response->getContent()));
        $this->assertSame(3, count($lines));
        $this->assertStringContainsString('Type,Name,"Local name",Category', $lines[0]);
        $this->assertStringContainsString('Crocin 500 Tablet', $lines[1]);
    }

    public function test_the_example_file_imports_cleanly_with_opening_stock(): void
    {
        $file = $this->csv(ProductImporter::EXAMPLE_ROWS);

        $this->post('/api/v1/products/import', ['file' => $file])->assertOk()
            ->assertJsonPath('ok', 2)->assertJsonPath('errors', 0)->assertJsonPath('rows.0.status', 'ok');
        $this->assertSame(0, Product::count()); // a dry run writes nothing

        $this->post('/api/v1/products/import', ['file' => $this->csv(ProductImporter::EXAMPLE_ROWS), 'commit' => 1])
            ->assertCreated()->assertJsonPath('imported', 2);

        $crocin = Product::where('name', 'Crocin 500 Tablet')->firstOrFail();
        $this->assertSame('medical', $crocin->type);
        $this->assertSame(3000, $crocin->mrp_paise);
        $this->assertSame(50, $crocin->min_stock_qty); // 5 strips × 10 tablets
        $this->assertSame('Paracetamol', $crocin->medicine->generic_name);
        $this->assertSame('NONE', $crocin->medicine->schedule->code);
        $this->assertSame('GSK', $crocin->manufacturer->name);
        $this->assertSame('Tablets & Capsules', $crocin->category->name);
        $this->assertSame(['8900000000011'], $crocin->barcodes->pluck('barcode')->all());
        $this->assertSame(10, $crocin->pricingUnit()->factor_to_base);

        $batch = StockBatch::where('product_id', $crocin->id)->firstOrFail();
        $this->assertSame('B123', $batch->batch_no);
        $this->assertSame('2028-05-31', $batch->expiry_date->toDateString());
        $this->assertSame(200, $batch->qty_sellable); // 20 strips
        $this->assertSame('234.000000', $batch->cost_rate); // 23.40 a strip = 234 paise a tablet

        $parle = Product::where('name', 'Parle-G 100g')->firstOrFail();
        $this->assertSame(48, (int) StockBatch::where('product_id', $parle->id)->sum('qty_sellable'));
        $this->assertFalse($parle->tracks_batch);
    }

    public function test_problems_are_reported_per_row_in_words_and_nothing_is_written(): void
    {
        app(SaveProduct::class)->handle($this->owner, [
            'type' => 'general', 'name' => 'Existing Soap', 'tax_rate_id' => TaxRate::where('name', 'GST 18%')->value('id'),
            'base_unit_id' => Unit::where('code', 'PCS')->value('id'), 'mrp_paise' => 1000, 'selling_price_paise' => 1000,
            'barcodes' => [['barcode' => '1111222233334']],
        ]);
        $file = $this->csv([
            $this->row(['Name' => 'existing  soap', 'Type' => 'general', 'Pack unit' => '', 'Pack size' => '', 'Base unit' => 'PCS', 'Opening qty' => '', 'Opening cost' => '', 'Batch no' => '', 'Expiry' => '']),
            $this->row(['Name' => 'Bad Row', 'Type' => 'thing', 'GST' => 'GST 99%', 'Base unit' => 'XYZ', 'MRP' => '10', 'Selling price' => '12.345', 'Barcodes' => '1111222233334', 'Expiry' => '2020-01']),
            $this->row(['Name' => 'Twice']),
            $this->row(['Name' => 'twice']),
        ]);

        $result = $this->post('/api/v1/products/import', ['file' => $file])->assertOk()->json();

        $this->assertSame(1, $result['ok']); // "Twice" itself is fine; its repeat on the next line is the problem
        $this->assertSame(3, $result['errors']);
        $this->assertStringContainsString('already in the shop', $result['rows'][0]['problems'][0]);
        $bad = implode(' ', $result['rows'][1]['problems']);
        $this->assertStringContainsString('Type must be', $bad);
        $this->assertStringContainsString('GST must be one of', $bad);
        $this->assertStringContainsString('Base unit must be', $bad);
        $this->assertStringContainsString('Selling price must be an amount', $bad);
        $this->assertStringContainsString('already belongs to a product', $bad);
        $this->assertStringContainsString('Expiry is already past', $bad);
        $this->assertStringContainsString('appears twice', implode(' ', $result['rows'][3]['problems'])); // name repeated
        $this->assertStringContainsString('Barcode 8900000000011 appears twice', implode(' ', $result['rows'][3]['problems']));

        // Committing a file with problems is refused and writes nothing.
        $this->post('/api/v1/products/import', ['file' => $this->csv([$this->row(['Name' => 'Fine'])]), 'commit' => 1])->assertCreated();
        $this->post('/api/v1/products/import', ['file' => $this->csv([$this->row(['Name' => 'Also fine', 'Barcodes' => '']), $this->row(['Name' => 'Fine', 'Barcodes' => ''])]), 'commit' => 1])
            ->assertStatus(409)->assertJsonPath('code', 'import_has_errors');
        $this->assertSame(2, Product::count()); // Existing Soap and Fine only
    }

    public function test_a_medicine_with_opening_stock_needs_batch_and_expiry_and_a_general_item_does_not(): void
    {
        $result = $this->post('/api/v1/products/import', ['file' => $this->csv([
            $this->row(['Name' => 'Med', 'Batch no' => '', 'Expiry' => '']),
            $this->row(['Name' => 'Gen', 'Type' => 'general', 'Batch no' => '', 'Expiry' => '', 'Barcodes' => '']),
        ])])->assertOk()->json();

        $this->assertSame('error', $result['rows'][0]['status']);
        $this->assertStringContainsString('Batch no is required', implode(' ', $result['rows'][0]['problems']));
        $this->assertSame('ok', $result['rows'][1]['status']);
    }

    public function test_columns_may_be_left_out_and_unknown_ones_are_refused(): void
    {
        $short = ['Type', 'Name', 'GST', 'Base unit', 'Selling price'];
        $this->post('/api/v1/products/import', ['file' => $this->csv([['general', 'Plain Thing', 'GST 5%', 'pcs', '12']], $short), 'commit' => 1])
            ->assertCreated()->assertJsonPath('imported', 1);
        $this->assertSame(1200, Product::where('name', 'Plain Thing')->value('selling_price_paise'));

        $this->post('/api/v1/products/import', ['file' => $this->csv([['general', 'X', '5']], ['Type', 'Name', 'Price'])])
            ->assertOk()->assertJsonPath('errors', 1)->assertJsonFragment(['problems' => ['Unknown columns: Price. Use the column names from the template.']]);
    }

    public function test_only_a_product_manager_may_import_and_only_a_small_csv(): void
    {
        $this->actingAs($this->userWithRole(RoleName::Cashier));
        $this->post('/api/v1/products/import', ['file' => $this->csv([$this->row()])])->assertForbidden();
        $this->get('/api/v1/products/import/template')->assertForbidden();

        $this->actingAs($this->owner);
        $this->post('/api/v1/products/import', ['file' => UploadedFile::fake()->create('big.csv', 3000, 'text/csv')])->assertStatus(422);
        $this->post('/api/v1/products/import', ['file' => UploadedFile::fake()->image('photo.jpg')])->assertStatus(422);
        $this->post('/api/v1/products/import', [])->assertStatus(422);
    }
}
