<?php

namespace Tests\Feature;

use App\Actions\AddOpeningStock;
use App\Actions\SaveProduct;
use App\Enums\RoleName;
use App\Models\Customer;
use App\Models\CustomerLedgerEntry;
use App\Models\DrugSchedule;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockBatch;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Fixes from the December 2026 release audit (docs/AUDIT_2026-12.md, findings A-05 to A-14). */
class AuditFixesTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $cashier;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-25 11:00', 'Asia/Kolkata'));
        Storage::fake('local');
        (new ReferenceDataSeeder)->run();
        $this->owner = $this->userWithRole(RoleName::Owner);
        $this->cashier = $this->userWithRole(RoleName::Cashier);
        $this->actingAs($this->owner);
    }

    private function keyedPost(string $uri, array $body = []): TestResponse
    {
        return $this->postJson($uri, $body, ['Idempotency-Key' => (string) Str::uuid()]);
    }

    /** A medicine sold by the strip at Rs 30 (MRP Rs 30 unless told otherwise), 10 strips in stock. */
    private function medicine(int $mrpPaise = 3000, ?int $scheduleId = null, string $name = 'Crocin 500'): Product
    {
        $product = app(SaveProduct::class)->handle($this->owner, [
            'type' => 'medical', 'name' => $name, 'tax_rate_id' => TaxRate::where('name', 'GST 5%')->value('id'),
            'base_unit_id' => Unit::where('code', 'TAB')->value('id'), 'pack_unit_id' => Unit::where('code', 'STRIP')->value('id'), 'pack_size' => 10,
            'mrp_paise' => $mrpPaise, 'selling_price_paise' => 3000, 'medicine' => ['generic_name' => 'Paracetamol', 'drug_schedule_id' => $scheduleId],
        ]);
        // A medicine's opening stock needs an MRP (mrp_required); a batch without one is only ever a legacy row, so it is written directly.
        app(AddOpeningStock::class)->handle($this->owner, $product, [['qty' => 10, 'cost_paise' => 2000, 'mrp_paise' => $mrpPaise ?: 3000, 'selling_price_paise' => 3000, 'batch_no' => 'B1', 'expiry_date' => '2028-01-31']]);
        if ($mrpPaise === 0) {
            StockBatch::where('product_id', $product->id)->update(['mrp_paise' => 0]);
        }

        return $product->refresh();
    }

    /** @param array<int, array<string, mixed>> $payments */
    private function sale(Product $product, int $strips, array $payments, array $extra = []): TestResponse
    {
        return $this->postJson('/api/v1/sales', $extra + [
            'ulid' => (string) Str::ulid(),
            'lines' => [['product_id' => $product->id, 'unit' => 'pack', 'qty' => $strips, 'batch_id' => null, 'discount_percent' => 0]],
            'payments' => $payments,
        ]);
    }

    public function test_money_taken_on_a_bill_is_not_undone_from_the_statement_in_the_real_flow(): void
    {
        $product = $this->medicine();
        $customerId = $this->postJson('/api/v1/customers', ['name' => 'Ramesh', 'credit_limit_paise' => 100000])->assertCreated()->json('id');
        // Rs 300 bill: Rs 200 cash now, Rs 100 udhar. The ledger gets a sale line and a payment line.
        $this->sale($product, 10, [['method' => 'cash', 'amount_paise' => 20000]], ['customer_id' => $customerId])->assertCreated();
        $this->assertSame(10000, Customer::find($customerId)->balance_paise);

        $entries = collect($this->getJson("/api/v1/customers/{$customerId}")->assertOk()->json('entries'));
        $payment = $entries->firstWhere('type', 'payment');
        $this->assertNotNull($payment);
        $this->assertFalse($payment['reversible'], 'money taken on a bill is corrected by cancelling the bill, never from the statement');
        $this->keyedPost("/api/v1/customers/{$customerId}/entries/{$payment['id']}/reverse", ['reason' => 'Wrong customer'])
            ->assertStatus(409)->assertJsonPath('code', 'entry_not_reversible');
        $this->assertSame(10000, Customer::find($customerId)->balance_paise);
        $this->assertSame(0, CustomerLedgerEntry::where('type', 'reversal')->count());
    }

    public function test_cash_back_on_a_part_paid_udhar_bill_is_capped_at_what_was_paid_and_the_rest_comes_off_the_udhar(): void
    {
        $product = $this->medicine();
        $customerId = $this->postJson('/api/v1/customers', ['name' => 'Sunita', 'credit_limit_paise' => 100000])->json('id');
        $bill = $this->sale($product, 10, [['method' => 'cash', 'amount_paise' => 10000]], ['customer_id' => $customerId])->assertCreated()->json();
        $this->assertSame(20000, Customer::find($customerId)->balance_paise);

        // The preview already says how much can go back as money.
        $this->keyedPost("/api/v1/sales/{$bill['id']}/returns/preview", ['lines' => [['line_no' => 1, 'qty' => 10]]])
            ->assertOk()->assertJsonPath('totals.total_paise', 30000)->assertJsonPath('totals.refundable_cash_paise', 10000);

        $note = $this->keyedPost("/api/v1/sales/{$bill['id']}/returns", [
            'lines' => [['line_no' => 1, 'qty' => 10]], 'reason' => 'Wrong medicine', 'refund_mode' => 'refund', 'refund_method' => 'cash',
        ])->assertCreated()->json();
        $this->assertSame([30000, 10000, 20000], [$note['totals']['total_paise'], $note['cash_back_paise'], $note['off_udhar_paise']]);
        $this->assertSame(10000, (int) Payment::where('direction', 'out')->sum('amount_paise'), 'the drawer gives back only what it received');
        $this->assertSame(0, Customer::find($customerId)->balance_paise, 'the udhar part of the bill is cleared');
        $this->assertDatabaseHas('customer_ledger_entries', ['customer_id' => $customerId, 'type' => 'return', 'credit_paise' => 20000]);

        // A fully paid bill still gives everything back as money.
        $paid = $this->sale($this->medicine(3000, null, 'Dolo 650'), 2, [['method' => 'upi', 'amount_paise' => 6000]])->assertCreated()->json();
        $this->keyedPost("/api/v1/sales/{$paid['id']}/returns/preview", ['lines' => [['line_no' => 1, 'qty' => 2]]])->assertOk()->assertJsonPath('totals.refundable_cash_paise', 6000);
    }

    public function test_a_prescription_photo_is_added_by_whoever_bills_and_removed_only_by_the_medicine_keeper(): void
    {
        $product = $this->medicine();
        $this->actingAs($this->cashier);
        $bill = $this->sale($product, 1, [['method' => 'cash', 'amount_paise' => 3000]], ['prescription' => ['prescriber_name' => 'Dr. Meena Joshi', 'patient_name' => 'Suresh Pawar']])->assertCreated()->json();
        $photo = $this->post('/api/v1/attachments', ['kind' => 'prescription_photo', 'owner_id' => $bill['prescription']['id'], 'file' => UploadedFile::fake()->image('rx.jpg', 600, 800)])->assertCreated()->json();

        $this->deleteJson("/api/v1/attachments/{$photo['id']}")->assertForbidden();
        $this->actingAs($this->userWithRole(RoleName::Pharmacist));
        $this->deleteJson("/api/v1/attachments/{$photo['id']}")->assertNoContent();
    }

    public function test_a_returns_only_role_can_open_the_bill_and_the_credit_note_but_not_bill(): void
    {
        $product = $this->medicine();
        $bill = $this->sale($product, 1, [['method' => 'cash', 'amount_paise' => 3000]])->assertCreated()->json();
        $noteId = $this->keyedPost("/api/v1/sales/{$bill['id']}/returns", ['lines' => [['line_no' => 1, 'qty' => 1]], 'reason' => 'Damaged', 'refund_mode' => 'refund', 'refund_method' => 'cash'])->assertCreated()->json('id');

        Role::create(['name' => 'returns_desk', 'guard_name' => 'web'])->givePermissionTo('sales.return');
        $clerk = User::factory()->create(['store_id' => $this->owner->store_id]);
        $clerk->assignRole('returns_desk');
        $this->actingAs($clerk);
        $this->getJson("/api/v1/sales/{$bill['id']}")->assertOk();
        $this->getJson("/api/v1/returns/{$noteId}")->assertOk();
        $this->getJson('/api/v1/sales')->assertOk();
        $this->sale($product, 1, [['method' => 'cash', 'amount_paise' => 3000]])->assertForbidden();
    }

    public function test_a_new_password_or_a_switched_off_login_revokes_phone_tokens(): void
    {
        auth()->forgetGuards();
        $token = $this->postJson('/api/v1/auth/token', ['username' => $this->cashier->username, 'password' => 'password', 'device' => 'Phone'])->assertCreated()->json('token');
        $this->getJson('/api/v1/auth/me', ['Authorization' => "Bearer {$token}"])->assertOk();

        $this->actingAs($this->owner);
        $body = ['name' => $this->cashier->name, 'username' => $this->cashier->username, 'locale' => 'en', 'is_pharmacist' => false, 'is_active' => true, 'roles' => [RoleName::Cashier->value]];
        $this->putJson("/api/v1/users/{$this->cashier->id}", $body)->assertOk(); // no password change: the phone stays signed in
        $this->assertSame(1, $this->cashier->tokens()->count());
        $this->putJson("/api/v1/users/{$this->cashier->id}", $body + ['password' => 'new-pass-12345'])->assertOk();
        $this->assertSame(0, $this->cashier->tokens()->count());
        auth()->forgetGuards();
        $this->getJson('/api/v1/auth/me', ['Authorization' => "Bearer {$token}"])->assertUnauthorized();

        $token = $this->postJson('/api/v1/auth/token', ['username' => $this->cashier->username, 'password' => 'new-pass-12345'])->assertCreated()->json('token');
        $this->actingAs($this->owner);
        $this->putJson("/api/v1/users/{$this->cashier->id}", ['is_active' => false] + $body)->assertOk();
        auth()->forgetGuards();
        $this->getJson('/api/v1/auth/me', ['Authorization' => "Bearer {$token}"])->assertUnauthorized();
    }

    public function test_a_schedule_switched_off_in_lists_stops_its_medicines_at_the_counter(): void
    {
        // A schedule of the shop's own that needs a prescription but no pharmacist PIN.
        $schedule = DrugSchedule::create(['code' => 'T', 'name' => 'Test schedule', 'sort_order' => 99, 'requires_prescription' => true, 'requires_prescriber' => true, 'requires_patient' => true]);
        $product = $this->medicine(3000, $schedule->id);
        $schedule->update(['is_enabled' => false]);

        $this->sale($product, 1, [['method' => 'cash', 'amount_paise' => 3000]], ['prescription' => ['prescriber_name' => 'Dr. Joshi', 'patient_name' => 'Suresh']])
            ->assertStatus(409)->assertJsonPath('code', 'schedule_disabled');
        $this->assertSame(0, Sale::count());

        $schedule->update(['is_enabled' => true]);
        $this->sale($product, 1, [['method' => 'cash', 'amount_paise' => 3000]], ['prescription' => ['prescriber_name' => 'Dr. Joshi', 'patient_name' => 'Suresh']])->assertCreated();
    }

    public function test_a_typed_price_on_a_medicine_without_mrp_is_capped_at_the_batch_price(): void
    {
        $product = $this->medicine(0);
        $line = ['product_id' => $product->id, 'unit' => 'pack', 'qty' => 1, 'batch_id' => null, 'discount_percent' => 0];
        $cart = fn (int $price) => ['ulid' => (string) Str::ulid(), 'lines' => [$line + ['price_paise' => $price]], 'payments' => [['method' => 'cash', 'amount_paise' => $price]]];

        $this->postJson('/api/v1/sales', $cart(3001))->assertStatus(409)->assertJsonPath('code', 'price_above_mrp');
        $this->postJson('/api/v1/sales', $cart(2500))->assertCreated()->assertJsonPath('totals.total_paise', 2500);
    }

    public function test_a_discount_with_three_decimals_or_a_stray_space_is_refused_cleanly(): void
    {
        $product = $this->medicine();
        foreach (['5.123', '1e1', '5%', '.5'] as $bad) {
            $this->postJson('/api/v1/sales/preview', ['lines' => [['product_id' => $product->id, 'unit' => 'pack', 'qty' => 1, 'batch_id' => null, 'discount_percent' => $bad]]])
                ->assertStatus(422)->assertJsonValidationErrors(['lines.0.discount_percent']);
        }
        $this->postJson('/api/v1/sales/preview', ['lines' => [['product_id' => $product->id, 'unit' => 'pack', 'qty' => 1, 'batch_id' => null, 'discount_percent' => '12.5']]])->assertOk();
    }

    public function test_a_customer_switched_off_between_picking_and_paying_gets_a_translated_refusal(): void
    {
        $product = $this->medicine();
        $customerId = $this->postJson('/api/v1/customers', ['name' => 'Vitthal'])->json('id');
        Customer::whereKey($customerId)->update(['is_active' => false]);

        $this->sale($product, 1, [['method' => 'cash', 'amount_paise' => 3000]], ['customer_id' => $customerId])
            ->assertStatus(409)->assertJsonPath('code', 'customer_unavailable');
    }

    public function test_an_unknown_username_is_refused_like_a_wrong_password(): void
    {
        auth()->forgetGuards();
        $this->postJson('/api/v1/auth/token', ['username' => 'nobody-here', 'password' => 'whatever-1'])->assertStatus(422)->assertJsonValidationErrors(['username']);
        $this->postJson('/api/v1/auth/token', ['username' => $this->cashier->username, 'password' => 'whatever-1'])->assertStatus(422)->assertJsonValidationErrors(['username']);
    }
}
