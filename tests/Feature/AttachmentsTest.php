<?php

namespace Tests\Feature;

use App\Actions\AddOpeningStock;
use App\Actions\SaveProduct;
use App\Enums\RoleName;
use App\Models\Attachment;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Store;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Photos and scans: product photo, supplier invoice, prescription photo; stored privately, served by signed link. */
class AttachmentsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->owner = $this->userWithRole(RoleName::Owner);
        (new ReferenceDataSeeder)->run();
        $this->actingAs($this->owner);
    }

    private function medicine(string $name = 'Crocin 500'): Product
    {
        return app(SaveProduct::class)->handle($this->owner, [
            'type' => 'medical', 'name' => $name, 'tax_rate_id' => TaxRate::where('name', 'GST 5%')->value('id'),
            'base_unit_id' => Unit::where('code', 'TAB')->value('id'), 'pack_unit_id' => Unit::where('code', 'STRIP')->value('id'), 'pack_size' => 10,
            'mrp_paise' => 3000, 'selling_price_paise' => 3000, 'is_quick_item' => true, 'medicine' => ['generic_name' => 'Paracetamol'],
        ]);
    }

    public function test_a_product_photo_is_shrunk_stored_privately_shown_on_lists_and_replaced_by_the_next_one(): void
    {
        $product = $this->medicine();
        app(AddOpeningStock::class)->handle($this->owner, $product, [['qty' => 2, 'cost_paise' => 2000, 'batch_no' => 'B1', 'expiry_date' => '2028-01-31']]);

        $first = $this->post('/api/v1/attachments', ['kind' => 'product_photo', 'owner_id' => $product->id, 'file' => UploadedFile::fake()->image('crocin.png', 3000, 1500)])
            ->assertCreated()->json();
        $this->assertSame(['image/jpeg', true], [$first['mime'], $first['is_image']]);
        $row = Attachment::findOrFail($first['id']);
        $this->assertSame([1280, 640], [$row->width, $row->height]); // longer side shrunk to 1280
        $this->assertStringStartsWith("uploads/{$this->owner->store_id}/product_photo/", $row->path);
        $this->assertStringEndsWith('.jpg', $row->path);
        Storage::disk('local')->assertExists([$row->path, $row->thumb_path]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'attachment.added']);

        // Lists carry the thumbnail link; the detail carries the photo; the sale screen's quick items too.
        $this->assertStringContainsString("/api/v1/files/{$row->id}?", $this->getJson('/api/v1/products')->json('data.0.photo_url'));
        $this->assertSame($row->id, $this->getJson("/api/v1/products/{$product->id}")->json('photo.id'));
        $this->assertStringContainsString('thumb=1', $this->getJson('/api/v1/pos/search?quick=1')->json('data.0.photo_url'));

        // The signed link serves the file without a session; a tampered one does not; a plain path never exists.
        $url = $first['thumb_url'];
        $this->flushSession();
        auth()->forgetGuards();
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->get(str_replace('thumb=1', 'thumb=0', $url))->assertStatus(403);
        $this->get("/api/v1/files/{$row->id}")->assertStatus(403);

        // A second photo replaces the first, files included.
        $this->actingAs($this->owner);
        $second = $this->post('/api/v1/attachments', ['kind' => 'product_photo', 'owner_id' => $product->id, 'file' => UploadedFile::fake()->image('new.jpg', 400, 400)])->assertCreated()->json();
        $this->assertSame(1, Attachment::where('owner_id', $product->id)->count());
        Storage::disk('local')->assertMissing($row->path);
        $this->assertSame([400, 400], [Attachment::find($second['id'])->width, Attachment::find($second['id'])->height]);

        $this->deleteJson("/api/v1/attachments/{$second['id']}")->assertNoContent();
        $this->assertSame(0, Attachment::count());
        $this->assertNull($this->getJson("/api/v1/products/{$product->id}")->json('photo'));
    }

    public function test_only_pictures_and_pdfs_are_accepted_and_the_owner_s_permission_decides(): void
    {
        $product = $this->medicine();
        $general = app(SaveProduct::class)->handle($this->owner, ['type' => 'general', 'name' => 'Lux soap', 'tax_rate_id' => TaxRate::where('name', 'GST 5%')->value('id'), 'base_unit_id' => Unit::where('code', 'PCS')->value('id'), 'mrp_paise' => 4000, 'selling_price_paise' => 3800]);

        $this->post('/api/v1/attachments', ['kind' => 'product_photo', 'owner_id' => $product->id, 'file' => UploadedFile::fake()->create('virus.exe', 10, 'application/octet-stream')])->assertStatus(422);
        $this->post('/api/v1/attachments', ['kind' => 'product_photo', 'owner_id' => $product->id, 'file' => UploadedFile::fake()->create('scan.pdf', 10, 'application/pdf')])->assertStatus(422); // a product photo must be a picture
        $this->post('/api/v1/attachments', ['kind' => 'product_photo', 'owner_id' => $product->id, 'file' => UploadedFile::fake()->image('huge.jpg')->size(6000)])->assertStatus(422);
        $this->post('/api/v1/attachments', ['kind' => 'product_photo', 'owner_id' => 999999, 'file' => UploadedFile::fake()->image('x.jpg')])->assertNotFound();
        $this->post('/api/v1/attachments', ['kind' => 'something', 'owner_id' => $product->id, 'file' => UploadedFile::fake()->image('x.jpg')])->assertStatus(422);

        // A pharmacist may photograph medicines, not general items; a cashier neither.
        $pharmacist = $this->userWithRole(RoleName::Pharmacist);
        $this->actingAs($pharmacist);
        $this->post('/api/v1/attachments', ['kind' => 'product_photo', 'owner_id' => $general->id, 'file' => UploadedFile::fake()->image('x.jpg')])->assertForbidden();
        $id = $this->post('/api/v1/attachments', ['kind' => 'product_photo', 'owner_id' => $product->id, 'file' => UploadedFile::fake()->image('x.jpg')])->assertCreated()->json('id');
        $this->actingAs($this->userWithRole(RoleName::Cashier));
        $this->post('/api/v1/attachments', ['kind' => 'product_photo', 'owner_id' => $product->id, 'file' => UploadedFile::fake()->image('x.jpg')])->assertForbidden();
        $this->deleteJson("/api/v1/attachments/{$id}")->assertForbidden();

        // Another shop's file does not exist for this one.
        $otherStore = Store::create(['name' => 'Other Kirana Stores']);
        $other = User::factory()->create(['store_id' => $otherStore->id]);
        $other->assignRole(RoleName::Owner->value);
        $this->actingAs($other)->deleteJson("/api/v1/attachments/{$id}")->assertNotFound();
        $this->assertSame(1, Attachment::count());
    }

    public function test_invoice_scans_go_on_a_purchase_and_prescription_photos_on_the_bill(): void
    {
        $product = $this->medicine();
        app(AddOpeningStock::class)->handle($this->owner, $product, [['qty' => 20, 'cost_paise' => 2000, 'batch_no' => 'B1', 'expiry_date' => '2028-01-31']]);
        $supplierId = $this->postJson('/api/v1/suppliers', ['name' => 'Medico Agencies'])->assertCreated()->json('id');
        $purchaseId = $this->postJson('/api/v1/purchases', ['supplier_id' => $supplierId, 'supplier_invoice_no' => 'INV-1', 'invoice_date' => '2026-12-01', 'lines' => [['product_id' => $product->id, 'unit' => 'pack', 'qty' => 5, 'rate_paise' => 2000, 'batch_no' => 'B7', 'expiry_month' => '2028-05', 'mrp_paise' => 3000]]])->assertCreated()->json('id');
        $this->assertInstanceOf(Purchase::class, Purchase::find($purchaseId));

        $pdf = $this->post('/api/v1/attachments', ['kind' => 'purchase_invoice', 'owner_id' => $purchaseId, 'file' => UploadedFile::fake()->create('invoice.pdf', 30, 'application/pdf')])->assertCreated()->json();
        $this->post('/api/v1/attachments', ['kind' => 'purchase_invoice', 'owner_id' => $purchaseId, 'file' => UploadedFile::fake()->image('page2.jpg', 800, 1200)])->assertCreated();
        $this->assertSame([false, null, 'invoice.pdf'], [$pdf['is_image'], $pdf['thumb_url'], $pdf['original_name']]);
        $shown = $this->getJson("/api/v1/purchases/{$purchaseId}")->assertOk()->json('attachments');
        $this->assertCount(2, $shown); // both stay: an invoice can have several pages
        $this->flushSession();
        auth()->forgetGuards();
        $this->get($pdf['url'])->assertOk()->assertHeader('Content-Type', 'application/pdf');

        // A prescription photo is attached from the bill page, by whoever may bill.
        $cashier = $this->userWithRole(RoleName::Cashier);
        $this->actingAs($cashier);
        $bill = $this->postJson('/api/v1/sales', [
            'ulid' => (string) Str::ulid(),
            'lines' => [['product_id' => $product->id, 'unit' => 'pack', 'qty' => 1, 'batch_id' => null, 'discount_percent' => 0]],
            'payments' => [['method' => 'cash', 'amount_paise' => 3000]],
            'prescription' => ['prescriber_name' => 'Dr. Meena Joshi', 'patient_name' => 'Suresh Pawar'],
        ])->assertCreated()->json();
        $prescriptionId = $bill['prescription']['id'];
        $this->post('/api/v1/attachments', ['kind' => 'prescription_photo', 'owner_id' => $prescriptionId, 'file' => UploadedFile::fake()->image('rx.jpg', 900, 1600)])->assertCreated();
        $this->assertCount(1, $this->getJson("/api/v1/sales/{$bill['id']}")->json('prescription.attachments'));
        $this->post('/api/v1/attachments', ['kind' => 'prescription_photo', 'owner_id' => $prescriptionId, 'file' => UploadedFile::fake()->create('rx.pdf', 10, 'application/pdf')])->assertCreated();

        // The invoice scan needs purchases.manage.
        $this->post('/api/v1/attachments', ['kind' => 'purchase_invoice', 'owner_id' => $purchaseId, 'file' => UploadedFile::fake()->image('x.jpg')])->assertForbidden();
    }
}
