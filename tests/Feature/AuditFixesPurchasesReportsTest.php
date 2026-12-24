<?php

namespace Tests\Feature;

use App\Actions\SaveProduct;
use App\Domain\Catalog\ProductImporter;
use App\Domain\Reports\ReportExporter;
use App\Domain\Reports\ReportLabels;
use App\Enums\RoleName;
use App\Models\Attachment;
use App\Models\CashSession;
use App\Models\Payment;
use App\Models\Product;
use App\Models\StockBatch;
use App\Models\Supplier;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Fixes from the December 2026 release audit, modules 6 to 11 (docs/AUDIT_2026-12.md, findings A-15 onwards). */
class AuditFixesPurchasesReportsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-25 11:00', 'Asia/Kolkata'));
        Storage::fake('local');
        (new ReferenceDataSeeder)->run();
        $this->owner = $this->userWithRole(RoleName::Owner);
        $this->actingAs($this->owner);
    }

    private function keyedPost(string $uri, array $body = []): TestResponse
    {
        return $this->postJson($uri, $body, ['Idempotency-Key' => (string) Str::uuid()]);
    }

    /** A user of this shop with exactly the permissions named. */
    private function userWith(string ...$permissions): User
    {
        $role = Role::create(['name' => 'audit-'.Str::lower(Str::random(6)), 'guard_name' => 'web']);
        $role->givePermissionTo($permissions);
        $user = User::factory()->create(['store_id' => $this->owner->store_id]);
        $user->assignRole($role->name);

        return $user->refresh();
    }

    private function general(string $name = 'Sugar 1kg', int $mrp = 5000): Product
    {
        return app(SaveProduct::class)->handle($this->owner, [
            'type' => 'general', 'name' => $name, 'tax_rate_id' => TaxRate::where('name', 'GST 5%')->value('id'),
            'base_unit_id' => Unit::where('code', 'PCS')->value('id'), 'mrp_paise' => $mrp, 'selling_price_paise' => 4800,
        ]);
    }

    private function medicine(string $name = 'Crocin 500', int $mrp = 3000): Product
    {
        return app(SaveProduct::class)->handle($this->owner, [
            'type' => 'medical', 'name' => $name, 'tax_rate_id' => TaxRate::where('name', 'GST 5%')->value('id'),
            'base_unit_id' => Unit::where('code', 'TAB')->value('id'), 'pack_unit_id' => Unit::where('code', 'STRIP')->value('id'), 'pack_size' => 10,
            'mrp_paise' => $mrp, 'selling_price_paise' => 3000, 'medicine' => ['generic_name' => 'Paracetamol', 'drug_schedule_id' => null],
        ]);
    }

    private function supplier(): Supplier
    {
        $id = $this->postJson('/api/v1/suppliers', ['name' => 'Mahalaxmi Pharma '.Str::random(4), 'mobile' => '9822000001', 'payment_terms_days' => 15])
            ->assertCreated()->json('id');

        return Supplier::findOrFail($id);
    }

    /** A confirmed purchase of 10 pieces at Rs 40 + 5% GST = Rs 420: [purchase id, batch]. */
    private function confirmedPurchase(Supplier $supplier, Product $product): array
    {
        $id = $this->postJson('/api/v1/purchases', [
            'supplier_id' => $supplier->id, 'supplier_invoice_no' => 'INV-'.Str::random(5), 'invoice_date' => '2026-12-24',
            'lines' => [['product_id' => $product->id, 'qty' => 10, 'rate_paise' => 4000]],
        ])->assertCreated()->json('id');
        $this->keyedPost("/api/v1/purchases/{$id}/confirm")->assertOk();

        return [$id, StockBatch::where('product_id', $product->id)->firstOrFail()];
    }

    // ---- supplier money ---------------------------------------------------------------------------------------

    public function test_a_bill_payment_is_capped_at_what_the_shop_still_owes_after_a_debit_note(): void
    {
        $supplier = $this->supplier();
        [$purchaseId, $batch] = $this->confirmedPurchase($supplier, $this->general());
        $this->assertSame(42000, $supplier->refresh()->balance_paise);

        // Half the goods go back; the debit note takes Rs 210 off what the shop owes, but the bill still reads Rs 420 due.
        $this->keyedPost('/api/v1/purchase-returns', [
            'supplier_id' => $supplier->id, 'reason' => 'Damaged in transit', 'settlement' => 'reduce_balance',
            'lines' => [['batch_id' => $batch->id, 'bucket' => 'sellable', 'qty_base' => 5]],
        ])->assertCreated();
        $this->assertSame(21000, $supplier->refresh()->balance_paise);

        $pay = fn (int $amount) => $this->keyedPost("/api/v1/suppliers/{$supplier->id}/payments", ['amount_paise' => $amount, 'method' => 'cash', 'purchase_id' => $purchaseId]);
        $pay(42000)->assertStatus(409)->assertJsonPath('code', 'overpaid')->assertJsonPath('due_paise', 21000);
        $pay(21001)->assertStatus(409)->assertJsonPath('code', 'overpaid');
        $this->assertSame(0, Payment::where('direction', 'out')->count());

        $pay(21000)->assertCreated();
        $this->assertSame(0, $supplier->refresh()->balance_paise, 'the supplier is paid off, not overpaid');
        $this->assertSame(21000, DB::table('purchases')->where('id', $purchaseId)->value('paid_paise'));
    }

    // ---- CSV import -------------------------------------------------------------------------------------------

    private function csv(array $overrides): UploadedFile
    {
        $row = array_merge(array_combine(ProductImporter::COLUMNS, ProductImporter::EXAMPLE_ROWS[0]), $overrides);
        $out = fopen('php://memory', 'w+');
        fputcsv($out, ProductImporter::COLUMNS);
        fputcsv($out, array_values($row));
        rewind($out);

        return UploadedFile::fake()->createWithContent('products.csv', stream_get_contents($out));
    }

    public function test_csv_import_opening_stock_needs_the_stock_adjust_permission(): void
    {
        $catalogOnly = $this->userWith('products.manage');
        $file = $this->csv(['Name' => 'Imported Soap', 'Opening qty' => '5', 'Opening cost' => '20']);

        $check = $this->actingAs($catalogOnly)->post('/api/v1/products/import', ['file' => $file])->assertOk();
        $this->assertSame(1, $check->json('errors'));
        $this->assertStringContainsString('stock-adjust permission', implode(' ', $check->json('rows.0.problems')));
        $this->actingAs($catalogOnly)->post('/api/v1/products/import', ['file' => $file, 'commit' => true])->assertStatus(409)->assertJsonPath('code', 'import_has_errors');
        $this->assertSame(0, Product::where('name', 'Imported Soap')->count());
        $this->assertSame(0, StockBatch::count());

        // The same file without opening stock is theirs to import; the owner may import it with the stock.
        $this->actingAs($catalogOnly)->post('/api/v1/products/import', ['file' => $this->csv(['Name' => 'Imported Soap', 'Opening qty' => '', 'Opening cost' => '', 'Batch no' => '', 'Expiry' => '']), 'commit' => true])->assertCreated();
        $this->actingAs($this->owner)->post('/api/v1/products/import', ['file' => $this->csv(['Name' => 'Imported Oil', 'Barcodes' => '', 'Opening qty' => '5', 'Opening cost' => '20']), 'commit' => true])->assertCreated();
        $this->assertSame(1, StockBatch::count());
    }

    public function test_csv_import_refuses_fields_longer_than_the_product_screen_allows(): void
    {
        $check = $this->post('/api/v1/products/import', ['file' => $this->csv(['Name' => 'Long Brand Soap', 'Brand' => str_repeat('b', 101), 'Rack' => str_repeat('r', 51)])])->assertOk();
        $problems = implode(' | ', $check->json('rows.0.problems'));
        $this->assertStringContainsString('Brand is too long (up to 100 characters)', $problems);
        $this->assertStringContainsString('Rack is too long (up to 50 characters)', $problems);
        $this->post('/api/v1/products/import', ['file' => $this->csv(['Name' => 'Long Brand Soap', 'Brand' => str_repeat('b', 100), 'Rack' => str_repeat('r', 50)])])
            ->assertOk()->assertJsonPath('errors', 0);
    }

    // ---- purchases --------------------------------------------------------------------------------------------

    public function test_deleting_a_draft_purchase_removes_its_invoice_scan_from_the_disk(): void
    {
        $supplier = $this->supplier();
        $draftId = $this->postJson('/api/v1/purchases', [
            'supplier_id' => $supplier->id, 'supplier_invoice_no' => 'INV-1', 'invoice_date' => '2026-12-24',
            'lines' => [['product_id' => $this->general()->id, 'qty' => 1, 'rate_paise' => 4000]],
        ])->assertCreated()->json('id');
        $this->post('/api/v1/attachments', ['kind' => Attachment::PURCHASE_INVOICE, 'owner_id' => $draftId, 'file' => UploadedFile::fake()->image('invoice.jpg', 400, 300)])->assertCreated();
        $scan = Attachment::sole();
        Storage::disk('local')->assertExists($scan->path);

        $this->deleteJson("/api/v1/purchases/{$draftId}")->assertNoContent();

        $this->assertSame(0, Attachment::count());
        Storage::disk('local')->assertMissing($scan->path);
        if ($scan->thumb_path !== null) {
            Storage::disk('local')->assertMissing($scan->thumb_path);
        }
    }

    public function test_return_lots_carry_the_cost_only_for_who_may_see_it(): void
    {
        $supplier = $this->supplier();
        $this->confirmedPurchase($supplier, $this->general());

        $this->getJson('/api/v1/purchase-returns/lots')->assertOk()->assertJsonStructure(['data' => [['cost_rate']]]);
        $this->actingAs($this->userWith('purchases.manage'))->getJson('/api/v1/purchase-returns/lots')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonMissingPath('data.0.cost_rate');
    }

    public function test_opening_stock_for_a_medicine_needs_an_mrp(): void
    {
        $medicine = $this->medicine(mrp: 0);
        $item = ['qty' => 2, 'cost_paise' => 2000, 'batch_no' => 'B1', 'expiry_month' => '2028-05'];

        $this->keyedPost("/api/v1/products/{$medicine->id}/opening-stock", ['items' => [$item]])->assertStatus(409)->assertJsonPath('code', 'mrp_required');
        $this->assertSame(0, StockBatch::count());
        $this->keyedPost("/api/v1/products/{$medicine->id}/opening-stock", ['items' => [$item + ['mrp_paise' => 3000]]])->assertCreated();
        // A general item may still be priced without an MRP (a loose kirana item has none).
        $this->keyedPost('/api/v1/products/'.$this->general('Loose Rice', 0)->id.'/opening-stock', ['items' => [['qty' => 2, 'cost_paise' => 2000]]])->assertCreated();
    }

    public function test_the_product_file_and_barcode_making_follow_who_manages_what(): void
    {
        $medicine = $this->medicine();
        $general = $this->general();
        $pharmacist = $this->userWithRole(RoleName::Pharmacist);
        $cashier = $this->userWithRole(RoleName::Cashier);

        $this->actingAs($cashier)->get('/api/v1/products/export')->assertForbidden();
        $this->actingAs($pharmacist)->get('/api/v1/products/export')->assertOk();
        $this->actingAs($pharmacist)->postJson("/api/v1/products/{$medicine->id}/barcode")->assertOk();
        $this->actingAs($pharmacist)->postJson("/api/v1/products/{$general->id}/barcode")->assertForbidden();
        $this->actingAs($this->owner)->postJson("/api/v1/products/{$general->id}/barcode")->assertOk();
        $this->assertSame(0, $general->refresh()->barcodes()->count() - 1);
    }

    // ---- cash day ---------------------------------------------------------------------------------------------

    public function test_a_payment_that_missed_its_day_stamp_is_adopted_by_the_next_opening_and_by_a_reopening(): void
    {
        $this->keyedPost('/api/v1/day/open', ['opening_cash_paise' => 0])->assertCreated();
        $first = CashSession::sole();
        // Money that arrived while the day was open but whose row carries no day (its lock queued behind the close).
        $orphan = Payment::create([
            'ulid' => (string) Str::ulid(), 'store_id' => $this->owner->store_id, 'direction' => 'in', 'method' => 'cash', 'amount_paise' => 700,
            'business_date' => '2026-12-25', 'user_id' => $this->owner->id, 'created_at' => now(),
        ]);
        DB::table('payments')->where('id', $orphan->id)->update(['cash_session_id' => null]);
        Carbon::setTestNow(now()->addMinutes(5));
        $this->keyedPost('/api/v1/day/close', ['counted_cash_paise' => 0])->assertOk();
        $this->assertNull($orphan->refresh()->cash_session_id);

        // Reopening the same day takes it (it was made after that day opened).
        $this->keyedPost("/api/v1/day/{$first->id}/reopen", ['reason' => 'Forgot a payment'])->assertOk();
        $this->assertSame($first->id, $orphan->refresh()->cash_session_id);
        $this->keyedPost('/api/v1/day/close', ['counted_cash_paise' => 700])->assertOk();

        // Another such row, then the next day's opening takes it although it is older than the previous closing.
        $late = Payment::create([
            'ulid' => (string) Str::ulid(), 'store_id' => $this->owner->store_id, 'direction' => 'in', 'method' => 'cash', 'amount_paise' => 300,
            'business_date' => '2026-12-25', 'user_id' => $this->owner->id, 'created_at' => now()->subMinutes(2),
        ]);
        DB::table('payments')->where('id', $late->id)->update(['cash_session_id' => null]);
        Carbon::setTestNow(Carbon::parse('2026-12-26 09:00', 'Asia/Kolkata'));
        $second = $this->keyedPost('/api/v1/day/open', ['opening_cash_paise' => 0])->assertCreated()->json('id');
        $this->assertSame($second, $late->refresh()->cash_session_id);
    }

    // ---- reports and exports ----------------------------------------------------------------------------------

    public function test_export_headings_count_one_day_show_unknown_labels_as_typed_and_say_when_lines_were_cut(): void
    {
        $report = [
            'key' => 'stock_summary',
            'columns' => [['key' => 'product', 'type' => 'text'], ['key' => 'unit', 'type' => 'label', 'prefix' => 'unit']],
            'rows' => [['product' => 'Rice', 'unit' => 'BORA'], ['product' => 'Tablets', 'unit' => 'TAB']],
            'totals' => [],
            'filters' => ['days' => 1],
            'truncated' => true,
        ];
        $path = app(ReportExporter::class)->write($report, 'xlsx', $this->owner->store, new ReportLabels('en'));
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($path));
        $text = '';
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $text .= $zip->getFromIndex($i);
        }
        $zip->close();
        unlink($path);

        $this->assertStringContainsString('1 day', $text);
        $this->assertStringNotContainsString('1 days', $text);
        $this->assertStringContainsString('Only the first 2 lines are shown', $text);
        $this->assertStringContainsString('BORA', $text, 'a custom unit code with no translation is shown as typed');
        $this->assertStringNotContainsString('unit.BORA', $text);
        $this->assertStringContainsString('tablets', $text);
    }

    public function test_the_stock_summary_remembers_the_ledger_check_instead_of_walking_every_batch_each_time(): void
    {
        $this->getJson('/api/v1/stock/summary')->assertOk()->assertJsonPath('ledger_mismatches', 0);
        $this->assertTrue(Cache::has('stock-mismatches:'.$this->owner->store_id));
    }

    // ---- platform ---------------------------------------------------------------------------------------------

    public function test_every_answer_carries_the_browser_hardening_headers(): void
    {
        $response = $this->getJson('/api/v1/app/status')->assertOk();
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $response->assertHeader('Referrer-Policy', 'same-origin');
        $this->get('/')->assertHeader('X-Frame-Options', 'SAMEORIGIN');
    }

    public function test_the_visitor_address_comes_from_the_proxy_header_only_when_the_proxy_is_trusted(): void
    {
        $forwarded = ['REMOTE_ADDR' => '10.0.0.5', 'HTTP_X_FORWARDED_FOR' => '203.0.113.7'];

        config(['shop.trusted_proxies' => '']);
        $this->assertSame('10.0.0.5', $this->call('GET', '/api/v1/app/status', [], [], [], $forwarded)->baseRequest->ip());

        config(['shop.trusted_proxies' => '10.0.0.0/8, 192.168.0.1']);
        $this->assertSame('203.0.113.7', $this->call('GET', '/api/v1/app/status', [], [], [], $forwarded)->baseRequest->ip());

        config(['shop.trusted_proxies' => '*']);
        $this->assertSame('203.0.113.7', $this->call('GET', '/api/v1/app/status', [], [], [], $forwarded)->baseRequest->ip());

        // A proxy that is not on the list cannot pretend to be someone else.
        config(['shop.trusted_proxies' => '192.168.0.1']);
        $this->assertSame('10.0.0.5', $this->call('GET', '/api/v1/app/status', [], [], [], $forwarded)->baseRequest->ip());
    }

    public function test_spent_request_keys_older_than_a_week_are_pruned_by_the_schedule(): void
    {
        $row = fn (string $key, Carbon $when) => ['user_id' => $this->owner->id, 'key' => $key, 'method' => 'POST', 'path' => 'api/v1/sales', 'response_status' => 201, 'response_body' => '{}', 'created_at' => $when];
        DB::table('idempotency_keys')->insert([$row('old', now()->subDays(8)), $row('fresh', now()->subDays(6))]);

        $prune = collect(app(Schedule::class)->events())->first(fn ($event) => $event->description === 'prune-idempotency-keys');
        $this->assertNotNull($prune, 'the schedule names the pruning job');
        $prune->run(app());

        $this->assertSame(['fresh'], DB::table('idempotency_keys')->pluck('key')->all());
    }
}
