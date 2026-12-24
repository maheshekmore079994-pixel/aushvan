<?php

namespace Tests\Feature;

use App\Actions\AddOpeningStock;
use App\Actions\CompleteSale;
use App\Actions\PaySupplier;
use App\Actions\SaveProduct;
use App\Domain\Reports\ReportExporter;
use App\Enums\Permission;
use App\Enums\RoleName;
use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\CashSession;
use App\Models\Category;
use App\Models\Doctor;
use App\Models\DrugSchedule;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Payment;
use App\Models\Prescription;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Release audit (December 2026): tries to break day closing, expenses, reports, the settings screens
 * (shop, users, roles, lists, doctors) and the HTTP side of backups. Nothing here makes a real backup
 * archive (VACUUM INTO / ATTACH), so RefreshDatabase is safe.
 */
class AuditDayReportsSettingsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $cashier;

    private Product $soap;

    protected function setUp(): void
    {
        parent::setUp();
        $this->at('2026-11-27 09:00');
        $this->owner = $this->userWithRole(RoleName::Owner, ['username' => 'asha']);
        $this->cashier = $this->userWithRole(RoleName::Cashier, ['username' => 'ravi']);
        $this->soap = app(SaveProduct::class)->handle($this->owner, [
            'type' => 'general', 'name' => 'Lifebuoy Soap', 'tax_rate_id' => TaxRate::where('name', 'GST 18%')->value('id'),
            'base_unit_id' => Unit::where('code', 'PCS')->value('id'), 'mrp_paise' => 4000, 'selling_price_paise' => 4000,
        ]);
        app(AddOpeningStock::class)->handle($this->owner, $this->soap, [['qty' => 100, 'cost_paise' => 3000]]);
        $this->actingAs($this->owner);
    }

    // ---- helpers ----------------------------------------------------------------------------

    private function at(string $time): void
    {
        Carbon::setTestNow(Carbon::parse($time, 'Asia/Kolkata'));
    }

    private function keyedPost(string $uri, array $body = []): TestResponse
    {
        return $this->postJson($uri, $body, ['Idempotency-Key' => (string) Str::uuid()]);
    }

    private function sell(int $pieces, array $payments): Sale
    {
        return app(CompleteSale::class)->handle($this->cashier, [
            'ulid' => (string) Str::ulid(),
            'lines' => [['product_id' => $this->soap->id, 'unit' => 'pack', 'qty' => $pieces, 'batch_id' => null, 'discount_percent' => 0]],
            'payments' => $payments,
        ]);
    }

    private function cashSale(int $pieces): Sale
    {
        return $this->sell($pieces, [['method' => 'cash', 'amount_paise' => 4000 * $pieces]]);
    }

    private function categoryId(string $name): int
    {
        return (int) ExpenseCategory::where('store_id', $this->owner->store_id)->where('name', $name)->value('id');
    }

    private function supplier(): Supplier
    {
        return Supplier::create(['ulid' => (string) Str::ulid(), 'store_id' => $this->owner->store_id, 'name' => 'Mahalaxmi', 'search_text' => 'mahalaxmi'])->refresh();
    }

    private function figures(): array
    {
        return $this->getJson('/api/v1/day')->assertOk()->json('open.figures');
    }

    /** A user of this shop holding a custom role with exactly these permissions (roles are data, not the enum). */
    private function userWithPermissions(string $roleName, array $permissions): User
    {
        $this->actingAs($this->owner)->postJson('/api/v1/roles', ['name' => $roleName, 'permissions' => $permissions])->assertCreated();
        $user = User::factory()->create(['store_id' => $this->owner->store_id]);
        $user->assignRole($roleName);

        return $user->refresh();
    }

    private function userPayload(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Sunil Pawar', 'username' => 'sunil', 'mobile' => null, 'password' => 'counter-pass-1', 'pin' => null,
            'locale' => 'mr', 'is_pharmacist' => false, 'pharmacist_reg_no' => null, 'is_active' => true, 'roles' => ['cashier'],
        ];
    }

    private function storePayload(array $overrides = []): array
    {
        return array_replace_recursive([
            'name' => 'Shree Medical & General Stores', 'address' => 'Main Road', 'village' => 'Wadgaon', 'taluka' => 'Maval', 'district' => 'Pune',
            'state_code' => '27', 'pincode' => '412106', 'phone' => '9800000000', 'gst_mode' => 'regular', 'gstin' => '27ABCDE1234F1Z5',
            'settings' => ['udhar_overdue_days' => 30],
        ], $overrides);
    }

    private function exportBody(TestResponse $response): string
    {
        return file_get_contents($response->baseResponse->getFile()->getPathname());
    }

    // ---- day closing ------------------------------------------------------------------------

    public function test_opening_a_day_twice_leaves_exactly_one_open_session(): void
    {
        $this->keyedPost('/api/v1/day/open', ['opening_cash_paise' => 10000])->assertCreated();
        $this->keyedPost('/api/v1/day/open', ['opening_cash_paise' => 99])->assertStatus(409)->assertJsonPath('code', 'day_already_open');
        // Another operator trying the same thing meets the same refusal.
        $this->actingAs($this->cashier)->keyedPost('/api/v1/day/open', ['opening_cash_paise' => 5])->assertStatus(409)->assertJsonPath('code', 'day_already_open');

        $this->assertSame(1, CashSession::count());
        $this->assertSame(10000, CashSession::sole()->opening_cash_paise);
        $this->assertSame(1, AuditLog::where('action', 'day.opened')->count());
    }

    public function test_closing_with_negative_fractional_or_non_numeric_cash_is_refused_and_the_day_stays_open(): void
    {
        $this->keyedPost('/api/v1/day/open', ['opening_cash_paise' => 10000])->assertCreated();
        $this->keyedPost('/api/v1/day/open', ['opening_cash_paise' => -1])->assertStatus(422)->assertJsonValidationErrors('opening_cash_paise');

        foreach ([-1, 100.5, '12abc', '1e3', null, 100000000001] as $counted) {
            $this->keyedPost('/api/v1/day/close', ['counted_cash_paise' => $counted])->assertStatus(422)->assertJsonValidationErrors('counted_cash_paise');
        }
        $this->keyedPost('/api/v1/day/close', ['counted_cash_paise' => 10000, 'note' => str_repeat('x', 301)])->assertStatus(422)->assertJsonValidationErrors('note');

        $this->assertSame(CashSession::OPEN, CashSession::sole()->status);
        $this->assertSame(0, AuditLog::where('action', 'day.closed')->count());
        // Money kept as a numeric string is still whole paise and is accepted.
        $this->keyedPost('/api/v1/day/close', ['counted_cash_paise' => '10000'])->assertOk()->assertJsonPath('difference_paise', 0);
    }

    public function test_closing_twice_is_refused_and_the_first_count_is_kept(): void
    {
        $this->keyedPost('/api/v1/day/open', ['opening_cash_paise' => 10000])->assertCreated();
        $this->cashSale(1);
        $this->keyedPost('/api/v1/day/close', ['counted_cash_paise' => 13900, 'note' => 'One rupee short'])->assertOk()->assertJsonPath('difference_paise', -100);
        $this->keyedPost('/api/v1/day/close', ['counted_cash_paise' => 14000])->assertStatus(409)->assertJsonPath('code', 'day_not_open');

        $session = CashSession::sole();
        $this->assertSame(13900, $session->counted_cash_paise);
        $this->assertSame(14000, $session->expected_cash_paise);
        $this->assertSame('One rupee short', $session->note);
        $this->assertSame(1, AuditLog::where('action', 'day.closed')->count());
    }

    public function test_every_kind_of_cash_movement_lands_in_the_drawer_figure_once(): void
    {
        $this->keyedPost('/api/v1/day/open', ['opening_cash_paise' => 50000])->assertCreated();
        $this->at('2026-11-27 09:30');

        $sale = $this->cashSale(2);                                                                        // +80 cash sale
        $this->postJson("/api/v1/sales/{$sale->id}/returns", [
            'lines' => [['line_no' => 1, 'qty' => 1, 'bucket' => 'sellable']],
            'reason' => 'Did not need it', 'refund_mode' => 'refund', 'refund_method' => 'cash',
        ], ['Idempotency-Key' => 'audit-ret-1'])->assertCreated();                                          // −40 cash refund
        $this->keyedPost('/api/v1/expenses', ['expense_category_id' => $this->categoryId('Tea & snacks'), 'amount_paise' => 2500, 'method' => 'cash'])->assertCreated(); // −25
        $this->keyedPost('/api/v1/day/movements', ['type' => 'bank_deposit', 'amount_paise' => 10000])->assertCreated(); // −100
        app(PaySupplier::class)->handle($this->owner, $this->supplier(), 12000, 'cash');                   // −120
        $this->keyedPost('/api/v1/expenses', ['expense_category_id' => $this->categoryId('Electricity'), 'amount_paise' => 9000, 'method' => 'upi'])->assertCreated(); // not cash

        $figures = $this->figures();
        $this->assertSame(8000, $figures['cash']['cash_sales']);
        $this->assertSame(4000, $figures['cash']['refunds']);
        $this->assertSame(2500, $figures['cash']['expenses']);
        $this->assertSame(10000, $figures['cash']['cash_out_paise']);
        $this->assertSame(12000, $figures['cash']['paid_to_suppliers']);
        $this->assertSame(0, $figures['cash']['other_in']);
        $this->assertSame(0, $figures['cash']['other_out']);
        // 500 + 80 − 40 − 25 − 100 − 120 = 295
        $this->assertSame(29500, $figures['expected_cash_paise']);
        $this->assertSame(1, $figures['bills']['count']);

        $closed = $this->keyedPost('/api/v1/day/close', ['counted_cash_paise' => 29500])->assertOk();
        $closed->assertJsonPath('expected_cash_paise', 29500)->assertJsonPath('difference_paise', 0)->assertJsonPath('figures.cash.refunds', 4000);
        $this->assertSame(0, Payment::whereNull('cash_session_id')->count());
    }

    public function test_a_payment_after_closing_and_before_the_next_opening_is_adopted_by_the_next_day(): void
    {
        $this->keyedPost('/api/v1/day/open', ['opening_cash_paise' => 0])->assertCreated();
        $this->at('2026-11-27 18:00');
        $this->keyedPost('/api/v1/day/close', ['counted_cash_paise' => 0])->assertOk();
        $first = CashSession::sole();

        $this->at('2026-11-27 21:00'); // a late bill after the count
        $this->cashSale(1);
        $this->assertNull(Payment::sole()->cash_session_id, 'a payment made while no day is open must not be stamped');
        $this->getJson("/api/v1/day/{$first->id}")->assertOk()->assertJsonPath('figures.cash.cash_sales', 0)->assertJsonPath('figures.expected_cash_paise', 0);

        $this->at('2026-11-28 09:00');
        $second = $this->keyedPost('/api/v1/day/open', ['opening_cash_paise' => 0])->assertCreated()->json('id');
        $this->assertSame($second, Payment::sole()->cash_session_id);
        $figures = $this->figures();
        $this->assertSame(4000, $figures['cash']['cash_sales']);
        $this->assertSame(4000, $figures['expected_cash_paise']);
        $this->assertSame(1, $figures['bills']['count']);
        $this->assertSame(1, AuditLog::where('action', 'day.opened')->latest('id')->first()->new_values['adopted_payments']);
        // The frozen day did not change.
        $this->getJson("/api/v1/day/{$first->id}")->assertOk()->assertJsonPath('figures.expected_cash_paise', 0);
    }

    public function test_reopening_needs_the_day_reopen_permission_whatever_the_role_is_called(): void
    {
        $this->keyedPost('/api/v1/day/open', ['opening_cash_paise' => 0])->assertCreated();
        $this->keyedPost('/api/v1/day/close', ['counted_cash_paise' => 0])->assertOk();
        $session = CashSession::sole();

        foreach ([RoleName::Cashier, RoleName::Pharmacist, RoleName::StoreManager] as $role) {
            $this->actingAs($this->userWithRole($role))->keyedPost("/api/v1/day/{$session->id}/reopen", ['reason' => 'Forgot a bill'])->assertForbidden();
        }
        $this->assertSame(CashSession::CLOSED, $session->refresh()->status);

        // A custom role holding only day.reopen may reopen (and may look at the day).
        $auditor = $this->userWithPermissions('Auditor', [Permission::DAY_REOPEN]);
        $this->actingAs($auditor)->getJson('/api/v1/day')->assertOk();
        $this->actingAs($auditor)->keyedPost("/api/v1/day/{$session->id}/reopen", ['reason' => 'Forgot a bill'])->assertOk()->assertJsonPath('status', 'open');
        // ...but not close it: that is day.close.
        $this->actingAs($auditor)->keyedPost('/api/v1/day/close', ['counted_cash_paise' => 0])->assertForbidden();
    }

    public function test_reopen_then_close_again_keeps_one_session_for_the_date(): void
    {
        $this->keyedPost('/api/v1/day/open', ['opening_cash_paise' => 0])->assertCreated();
        $this->at('2026-11-27 12:00');
        $this->cashSale(1);
        $this->at('2026-11-27 18:00');
        $this->keyedPost('/api/v1/day/close', ['counted_cash_paise' => 4000])->assertOk();
        $session = CashSession::sole();

        $this->at('2026-11-27 18:30');
        $this->cashSale(2); // forgotten, after the count
        $this->keyedPost("/api/v1/day/{$session->id}/reopen", ['reason' => 'Forgot a bill'])->assertOk()->assertJsonPath('figures.expected_cash_paise', 12000);
        $this->at('2026-11-27 18:45');
        $this->keyedPost('/api/v1/day/close', ['counted_cash_paise' => 12000])->assertOk()->assertJsonPath('expected_cash_paise', 12000)->assertJsonPath('difference_paise', 0);

        $this->assertSame(1, CashSession::count());
        $this->assertSame(1, CashSession::where('business_date', '2026-11-27')->count());
        $this->assertSame(2, Payment::where('cash_session_id', $session->id)->count());
        $this->getJson('/api/v1/day/history')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.reopened.reason', 'Forgot a bill');
        // The date is spent: it cannot be opened a second time, only reopened.
        $this->keyedPost('/api/v1/day/open', ['opening_cash_paise' => 0])->assertStatus(409)->assertJsonPath('code', 'day_already_closed');
        $this->assertSame(1, CashSession::count());
    }

    // ---- expenses ---------------------------------------------------------------------------

    public function test_expense_amounts_of_zero_negative_fractional_or_over_the_maximum_are_refused(): void
    {
        $rent = $this->categoryId('Rent');
        foreach ([0, -1, -500, 12.5, '12.5', 'abc', 100000000001, null] as $amount) {
            $this->keyedPost('/api/v1/expenses', ['expense_category_id' => $rent, 'amount_paise' => $amount, 'method' => 'cash'])
                ->assertStatus(422)->assertJsonValidationErrors('amount_paise');
        }
        $this->assertSame(0, Expense::count());
        $this->assertSame(0, Payment::count());
        $this->assertSame(0, AuditLog::where('action', 'expenses.recorded')->count());
        // The maximum itself is accepted (Rs 1,00,00,00,000.00).
        $this->keyedPost('/api/v1/expenses', ['expense_category_id' => $rent, 'amount_paise' => 100000000000, 'method' => 'bank'])->assertCreated();
    }

    public function test_cancelling_an_expense_twice_mirrors_the_payment_once(): void
    {
        $id = $this->keyedPost('/api/v1/expenses', ['expense_category_id' => $this->categoryId('Rent'), 'amount_paise' => 50000, 'method' => 'cash'])->assertCreated()->json('id');
        $this->keyedPost("/api/v1/expenses/{$id}/cancel", ['reason' => 'ab'])->assertStatus(422); // reason too short
        $this->keyedPost("/api/v1/expenses/{$id}/cancel", ['reason' => 'Entered twice'])->assertOk()->assertJsonPath('cancelled.reason', 'Entered twice');
        $this->keyedPost("/api/v1/expenses/{$id}/cancel", ['reason' => 'And again'])->assertStatus(409)->assertJsonPath('code', 'expense_cancelled');
        $this->actingAs($this->userWithRole(RoleName::StoreManager))->keyedPost("/api/v1/expenses/{$id}/cancel", ['reason' => 'Someone else'])->assertStatus(409);

        $this->assertSame(1, Payment::where('payable_id', $id)->where('direction', 'in')->count());
        $this->assertSame(1, Payment::where('payable_id', $id)->where('direction', 'out')->count());
        $this->assertSame('Entered twice', Expense::findOrFail($id)->cancel_reason);
        $this->assertSame(1, AuditLog::where('action', 'expenses.cancelled')->count());
    }

    /**
     * Documented behaviour (DayBook): a payment made while no day is open is adopted by the next day that
     * opens. So cancelling a cash expense after the count is allowed, leaves the closed day frozen, and the
     * money comes back as "other cash in" on the next day.
     */
    public function test_cancelling_a_cash_expense_after_the_day_closed_puts_the_cash_into_the_next_day(): void
    {
        $this->keyedPost('/api/v1/day/open', ['opening_cash_paise' => 100000])->assertCreated();
        $id = $this->keyedPost('/api/v1/expenses', ['expense_category_id' => $this->categoryId('Rent'), 'amount_paise' => 2500, 'method' => 'cash'])->assertCreated()->json('id');
        $this->at('2026-11-27 18:00');
        $this->keyedPost('/api/v1/day/close', ['counted_cash_paise' => 97500])->assertOk()->assertJsonPath('difference_paise', 0);
        $closed = CashSession::sole();

        $this->at('2026-11-27 19:00');
        $this->keyedPost("/api/v1/expenses/{$id}/cancel", ['reason' => 'Entered twice'])->assertOk();
        $mirror = Payment::where('payable_id', $id)->where('direction', 'in')->sole();
        $this->assertNull($mirror->cash_session_id);
        $this->getJson("/api/v1/day/{$closed->id}")->assertOk()
            ->assertJsonPath('figures.cash.expenses', 2500)->assertJsonPath('figures.cash.other_in', 0)->assertJsonPath('figures.expected_cash_paise', 97500);

        $this->at('2026-11-28 09:00');
        $this->keyedPost('/api/v1/day/open', ['opening_cash_paise' => 97500])->assertCreated();
        $figures = $this->figures();
        $this->assertSame(2500, $figures['cash']['other_in']);
        $this->assertSame(0, $figures['cash']['expenses']);
        $this->assertSame(100000, $figures['expected_cash_paise']);
        $this->assertSame(CashSession::where('status', CashSession::OPEN)->value('id'), $mirror->refresh()->cash_session_id);
    }

    public function test_expense_heads_are_one_per_name_whatever_the_letter_case(): void
    {
        $donation = $this->keyedPost('/api/v1/expense-categories', ['name' => 'Donation'])->assertCreated()->json('id');
        $this->keyedPost('/api/v1/expense-categories', ['name' => 'DONATION'])->assertCreated()->assertJsonPath('id', $donation);
        $this->keyedPost('/api/v1/expense-categories', ['name' => '  donation '])->assertCreated()->assertJsonPath('id', $donation);
        $this->assertSame(1, ExpenseCategory::where('store_id', $this->owner->store_id)->whereRaw('LOWER(name) = ?', ['donation'])->count());

        $festival = $this->keyedPost('/api/v1/expense-categories', ['name' => 'Festival'])->assertCreated()->json('id');
        $this->putJson("/api/v1/expense-categories/{$festival}", ['name' => 'Donation'])->assertStatus(422)->assertJsonValidationErrors('name');
        // Fixed 2026-12-25: renaming compares with LOWER(name) like creating does, so SQLite (the Windows desktop build)
        // and MySQL refuse the same case-duplicates.
        $this->putJson("/api/v1/expense-categories/{$festival}", ['name' => 'DONATION'])->assertStatus(422)->assertJsonValidationErrors('name');
        $this->putJson("/api/v1/expense-categories/{$festival}", ['name' => ' donation  '])->assertStatus(422)->assertJsonValidationErrors('name');
        $this->assertSame(1, ExpenseCategory::where('store_id', $this->owner->store_id)->whereRaw('LOWER(name) = ?', ['donation'])->count());
    }

    // ---- reports ----------------------------------------------------------------------------

    public function test_a_report_period_ending_before_it_starts_or_badly_spelled_is_refused(): void
    {
        $this->getJson('/api/v1/reports/sales_by_day?from=2026-11-27&to=2026-11-26')->assertStatus(422)->assertJsonValidationErrors('to');
        $this->getJson('/api/v1/reports/sales_by_day/export?format=csv&from=2026-11-27&to=2026-11-26')->assertStatus(422)->assertJsonValidationErrors('to');
        $this->getJson('/api/v1/reports/sales_by_day?from=27-11-2026')->assertStatus(422)->assertJsonValidationErrors('from');
        $this->getJson('/api/v1/reports/sales_by_day?from=2026-02-30')->assertStatus(422)->assertJsonValidationErrors('from');
        $this->getJson('/api/v1/reports/sales_by_item?type=cosmetics')->assertStatus(422)->assertJsonValidationErrors('type');
        $this->assertSame(0, AuditLog::where('action', 'reports.exported')->count());
    }

    public function test_a_400_day_period_is_served_and_the_days_filter_is_bounded(): void
    {
        $this->cashSale(1);
        $report = $this->getJson('/api/v1/reports/sales_by_day?from=2025-10-01&to=2026-11-27')->assertOk()->json();
        $this->assertSame('2025-10-01', $report['filters']['from']);
        $this->assertSame('2026-11-27', $report['filters']['to']);
        $this->assertSame(4000, $report['totals']['total']);
        $this->assertCount(1, $report['rows']);
        $this->assertFalse($report['truncated']);

        $this->getJson('/api/v1/reports/expiry?days=731')->assertStatus(422)->assertJsonValidationErrors('days');
        $this->getJson('/api/v1/reports/expiry?days=0')->assertStatus(422)->assertJsonValidationErrors('days');
        $this->getJson('/api/v1/reports/expiry?days=1.5')->assertStatus(422)->assertJsonValidationErrors('days');
        $this->getJson('/api/v1/reports/expiry?days=730')->assertOk();
    }

    public function test_an_unknown_report_key_is_not_found_in_every_form(): void
    {
        foreach (['nothing', 'sales_by_day2', 'SALES_BY_DAY', 'users'] as $key) {
            $this->getJson("/api/v1/reports/{$key}")->assertNotFound();
            $this->getJson("/api/v1/reports/{$key}/export?format=csv")->assertNotFound();
        }
        $this->assertSame(0, AuditLog::where('action', 'reports.exported')->count());
    }

    public function test_a_cashier_gets_no_report_and_a_plain_viewer_sees_neither_profit_nor_cost_in_headings_rows_or_files(): void
    {
        $this->cashSale(1);

        $this->actingAs($this->cashier);
        $this->getJson('/api/v1/reports')->assertForbidden();
        foreach (['sales_by_day', 'bills', 'expenses', 'stock_summary', 'day_closings'] as $key) {
            $this->getJson("/api/v1/reports/{$key}")->assertForbidden();
            $this->getJson("/api/v1/reports/{$key}/export?format=csv")->assertForbidden();
        }

        $viewer = $this->userWithPermissions('Viewer', [Permission::REPORTS_VIEW]);
        $this->actingAs($viewer);
        foreach (['sales_by_day' => 'profit', 'sales_by_item' => 'profit', 'bills' => 'profit', 'stock_summary' => 'value'] as $key => $hidden) {
            $report = $this->getJson("/api/v1/reports/{$key}?from=2026-11-01&to=2026-11-30")->assertOk()->json();
            $this->assertNotEmpty($report['rows'], "{$key} should have rows");
            $this->assertNotContains($hidden, array_column($report['columns'], 'key'), "{$key} headings");
            foreach ($report['rows'] as $row) {
                $this->assertArrayNotHasKey($hidden, $row, "{$key} rows");
            }
            $this->assertArrayNotHasKey($hidden, $report['totals'], "{$key} totals");
            $this->assertCount(count($report['columns']), $report['rows'][0], "{$key} rows carry only the visible columns");
        }
        // The file says the same as the screen.
        $csv = $this->exportBody($this->get('/api/v1/reports/sales_by_day/export?format=csv&lang=en&from=2026-11-01&to=2026-11-30')->assertOk());
        $lines = array_values(array_filter(explode("\n", trim($csv))));
        $this->assertStringNotContainsString('Profit', $csv);
        $this->assertCount(9, str_getcsv(ltrim($lines[0], "\xEF\xBB\xBF"))); // the ten columns minus profit
        $this->assertCount(9, str_getcsv($lines[1]));

        $this->actingAs($this->owner);
        $this->assertContains('profit', array_column($this->getJson('/api/v1/reports/sales_by_day')->json('columns'), 'key'));
    }

    public function test_every_export_format_works_in_marathi_and_hindi(): void
    {
        $this->cashSale(1);
        $expected = ['csv' => "\xEF\xBB\xBF", 'xlsx' => 'PK', 'pdf' => '%PDF'];
        foreach (['mr', 'hi'] as $lang) {
            foreach (ReportExporter::FORMATS as $format => $mime) {
                $response = $this->get("/api/v1/reports/sales_by_day/export?format={$format}&lang={$lang}&from=2026-11-01&to=2026-11-30")->assertOk();
                $this->assertStringStartsWith(strtolower(explode(';', $mime)[0]), strtolower((string) $response->headers->get('content-type')), "{$format}/{$lang} content type");
                $this->assertStringContainsString(".{$format}", (string) $response->headers->get('content-disposition'));
                $this->assertStringStartsWith($expected[$format], $this->exportBody($response), "{$format}/{$lang} file signature");
            }
        }
        $this->assertSame(6, AuditLog::where('action', 'reports.exported')->count());
        $this->getJson('/api/v1/reports/sales_by_day/export?format=csv&lang=ta')->assertStatus(422)->assertJsonValidationErrors('lang');
        $this->getJson('/api/v1/reports/sales_by_day/export?format=xls')->assertStatus(422)->assertJsonValidationErrors('format');
        $this->getJson('/api/v1/reports/sales_by_day/export')->assertStatus(422)->assertJsonValidationErrors('format');
    }

    public function test_csv_cells_a_spreadsheet_would_run_as_formulas_are_neutralised_but_negative_figures_are_not(): void
    {
        $this->keyedPost('/api/v1/day/open', ['opening_cash_paise' => 10000])->assertCreated();
        $rent = $this->categoryId('Rent');
        foreach (['=1+1', '+1+1', '-2-2', '@SUM(A1)', "\t=cmd|' /C calc'!A0"] as $description) {
            $this->keyedPost('/api/v1/expenses', ['expense_category_id' => $rent, 'amount_paise' => 100, 'method' => 'cash', 'description' => $description])->assertCreated();
        }
        $this->keyedPost('/api/v1/day/close', ['counted_cash_paise' => 9000])->assertOk()->assertJsonPath('difference_paise', -500);

        $csv = $this->exportBody($this->get('/api/v1/reports/expenses/export?format=csv&lang=en&from=2026-11-01&to=2026-11-30')->assertOk());
        // (The leading tab is trimmed by the request layer before it is stored; the "=" behind it is still caught.)
        foreach (["'=1+1", "'+1+1", "'-2-2", "'@SUM(A1)", "'=cmd|"] as $safe) {
            $this->assertStringContainsString($safe, $csv);
        }
        foreach ([',=1+1,', ',+1+1,', ',-2-2,', ',@SUM(A1),'] as $raw) {
            $this->assertStringNotContainsString($raw, $csv);
        }
        // A real negative amount (the day's shortfall) is a number and stays one.
        $closings = $this->exportBody($this->get('/api/v1/reports/day_closings/export?format=csv&lang=en&from=2026-11-01&to=2026-11-30')->assertOk());
        $this->assertStringContainsString('-5.00', $closings);
        $this->assertStringNotContainsString("'-5.00", $closings);
        // Product names leave through the same door.
        app(SaveProduct::class)->handle($this->owner, [
            'type' => 'general', 'name' => '=HYPERLINK("http://x")', 'tax_rate_id' => TaxRate::where('name', 'GST 18%')->value('id'),
            'base_unit_id' => Unit::where('code', 'PCS')->value('id'), 'mrp_paise' => 100, 'selling_price_paise' => 100,
        ]);
        $stock = $this->exportBody($this->get('/api/v1/reports/stock_summary/export?format=csv&lang=en')->assertOk());
        $this->assertStringContainsString("'=HYPERLINK", $stock);
    }

    // ---- shop settings ----------------------------------------------------------------------

    public function test_shop_settings_refuse_a_bad_gstin_pincode_overdue_days_or_gst_mode_and_record_a_mode_change(): void
    {
        foreach (['27ABCDE1234F1Z' => 'gstin', '27abcde1234f1z55' => 'gstin', '27ABCDE1234F0Z5' => 'gstin', '29ABCDE1234F1Z5' => 'gstin'] as $gstin => $field) {
            $this->putJson('/api/v1/store', $this->storePayload(['gstin' => $gstin]))->assertStatus(422)->assertJsonValidationErrors($field);
        }
        foreach (['4121', '4121067', 'ABCDEF', '41 210'] as $pincode) {
            $this->putJson('/api/v1/store', $this->storePayload(['pincode' => $pincode]))->assertStatus(422)->assertJsonValidationErrors('pincode');
        }
        foreach ([-1, 0, 366, 'thirty', 7.5] as $days) {
            $this->putJson('/api/v1/store', $this->storePayload(['settings' => ['udhar_overdue_days' => $days]]))->assertStatus(422)->assertJsonValidationErrors('settings.udhar_overdue_days');
        }
        $this->putJson('/api/v1/store', $this->storePayload(['settings' => ['max_discount_percent' => 101]]))->assertStatus(422)->assertJsonValidationErrors('settings.max_discount_percent');
        $this->putJson('/api/v1/store', $this->storePayload(['settings' => ['counter_prefix' => 'abc']]))->assertStatus(422)->assertJsonValidationErrors('settings.counter_prefix');
        $this->putJson('/api/v1/store', $this->storePayload(['gst_mode' => 'vat']))->assertStatus(422)->assertJsonValidationErrors('gst_mode');
        $this->putJson('/api/v1/store', $this->storePayload(['gst_mode' => 'composition', 'gstin' => null]))->assertStatus(422)->assertJsonValidationErrors('gstin');
        $this->putJson('/api/v1/store', $this->storePayload(['state_code' => '7']))->assertStatus(422)->assertJsonValidationErrors('state_code');
        $this->assertSame(0, AuditLog::where('action', 'settings.shop_updated')->count());
        $this->assertSame('unregistered', $this->owner->store->refresh()->gst_mode->value);

        // A valid change of GST mode is kept and audited with both values.
        $this->putJson('/api/v1/store', $this->storePayload(['gst_mode' => 'composition', 'gstin' => '27abcde1234f1z5']))->assertOk()
            ->assertJsonPath('gst_mode', 'composition')->assertJsonPath('gstin', '27ABCDE1234F1Z5')->assertJsonPath('settings.udhar_overdue_days', 30);
        $log = AuditLog::where('action', 'settings.shop_updated')->sole();
        $this->assertSame('unregistered', $log->old_values['gst_mode']);
        $this->assertSame('composition', $log->new_values['gst_mode']);
        $this->putJson('/api/v1/store', $this->storePayload(['gst_mode' => 'unregistered', 'gstin' => null, 'settings' => ['udhar_overdue_days' => 45]]))->assertOk()
            ->assertJsonPath('gst_mode', 'unregistered')->assertJsonPath('gstin', null)->assertJsonPath('settings.udhar_overdue_days', 45);
    }

    // ---- users ------------------------------------------------------------------------------

    public function test_a_manager_with_user_rights_cannot_make_an_owner_or_give_a_role_above_their_own(): void
    {
        $manager = $this->userWithRole(RoleName::StoreManager, ['username' => 'meena']);
        $manager->givePermissionTo(Permission::USERS_MANAGE);
        $this->actingAs($manager->refresh());

        $this->postJson('/api/v1/users', $this->userPayload(['roles' => ['owner']]))->assertForbidden()->assertJsonPath('code', 'owner_only');
        $this->postJson('/api/v1/users', $this->userPayload(['roles' => ['cashier', 'owner']]))->assertForbidden()->assertJsonPath('code', 'owner_only');
        // The pharmacist and cashier roles hold things a manager does not (billing, verifying): above their own.
        $this->postJson('/api/v1/users', $this->userPayload(['roles' => ['pharmacist']]))->assertForbidden()->assertJsonPath('code', 'role_above_own');
        $this->postJson('/api/v1/users', $this->userPayload(['roles' => ['cashier']]))->assertForbidden()->assertJsonPath('code', 'role_above_own');
        // Touching the owner's account at all is refused.
        $this->putJson("/api/v1/users/{$this->owner->id}", $this->userPayload(['username' => 'asha', 'password' => null, 'roles' => ['owner'], 'is_active' => false]))
            ->assertForbidden()->assertJsonPath('code', 'owner_only');
        // Nor can the manager promote themselves.
        $this->putJson("/api/v1/users/{$manager->id}", $this->userPayload(['username' => 'meena', 'password' => null, 'roles' => ['owner']]))->assertForbidden();
        $this->assertSame(0, User::where('username', 'sunil')->count());
        $this->assertTrue($this->owner->refresh()->is_active);
        $this->assertFalse($manager->refresh()->isOwner());

        // A role whose permissions are all within the manager's own may be given.
        $this->actingAs($this->owner)->postJson('/api/v1/roles', ['name' => 'Stock Helper', 'permissions' => [Permission::STOCK_ADJUST]])->assertCreated();
        $id = $this->actingAs($manager)->postJson('/api/v1/users', $this->userPayload(['roles' => ['Stock Helper']]))->assertCreated()->assertJsonPath('roles', ['Stock Helper'])->json('id');
        $this->putJson("/api/v1/users/{$id}", $this->userPayload(['password' => null, 'roles' => ['Stock Helper', 'store_manager']]))->assertOk();
        $this->putJson("/api/v1/users/{$id}", $this->userPayload(['password' => null, 'roles' => ['Stock Helper', 'cashier']]))->assertForbidden()->assertJsonPath('code', 'role_above_own');
    }

    public function test_the_last_owner_stays_on_and_weak_passwords_or_reused_usernames_are_refused(): void
    {
        $base = ['username' => 'asha', 'password' => null, 'pin' => null, 'roles' => ['owner']];
        $this->putJson("/api/v1/users/{$this->owner->id}", $this->userPayload($base + ['is_active' => false]))->assertStatus(409)->assertJsonPath('code', 'last_owner');
        $this->putJson("/api/v1/users/{$this->owner->id}", $this->userPayload(['username' => 'asha', 'password' => null, 'pin' => null, 'roles' => ['store_manager']]))->assertStatus(409)->assertJsonPath('code', 'last_owner');
        $this->assertTrue($this->owner->refresh()->is_active);
        $this->assertTrue($this->owner->isOwner());

        foreach (['short', 'abc1234', '', null] as $password) {
            $this->postJson('/api/v1/users', $this->userPayload(['password' => $password]))->assertStatus(422)->assertJsonValidationErrors('password');
        }
        foreach (['ASHA', ' asha ', 'Ravi', 'ab', 'has space', 'ab@shop', str_repeat('a', 51)] as $username) {
            $this->postJson('/api/v1/users', $this->userPayload(['username' => $username]))->assertStatus(422)->assertJsonValidationErrors('username');
        }
        // The PIN must be digits.
        $this->postJson('/api/v1/users', $this->userPayload(['pin' => '12a4']))->assertStatus(422)->assertJsonValidationErrors('pin');
        $this->postJson('/api/v1/users', $this->userPayload(['pin' => '123']))->assertStatus(422)->assertJsonValidationErrors('pin');
        $this->assertSame(2, User::count());
        // Renaming a user onto someone else's username is refused too.
        $this->putJson("/api/v1/users/{$this->cashier->id}", $this->userPayload(['username' => 'Asha', 'password' => null]))->assertStatus(422)->assertJsonValidationErrors('username');
        $this->assertSame('ravi', $this->cashier->refresh()->username);
        $this->assertTrue(Hash::check('password', $this->cashier->password));
    }

    public function test_a_switched_off_user_is_refused_on_the_next_request_by_session_and_by_bearer_token(): void
    {
        $token = $this->cashier->createToken('phone')->plainTextToken;
        $this->getJson('/api/v1/day', ['Authorization' => 'Bearer '.$token])->assertOk();

        $this->putJson("/api/v1/users/{$this->cashier->id}", $this->userPayload(['username' => 'ravi', 'password' => null, 'is_active' => false]))->assertOk()->assertJsonPath('is_active', false);

        // The phone's token is dead: either revoked outright on deactivation, or refused by the "active" check.
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $refused = $this->getJson('/api/v1/day', ['Authorization' => 'Bearer '.$token])->assertUnauthorized();
        if ($refused->json('code') !== 'account_disabled') {
            $this->assertSame(0, $this->cashier->tokens()->count(), 'a token that still exists must be refused as account_disabled');
        }
        $this->postJson('/api/v1/sales', ['ulid' => (string) Str::ulid(), 'lines' => [], 'payments' => []], ['Authorization' => 'Bearer '.$token])->assertUnauthorized();
        // A token that somehow survives (made after the switch-off) is refused by the middleware itself.
        $leftover = $this->cashier->refresh()->createToken('tablet')->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->flushSession(); // the test client shares one session store; the owner's browser session must not colour the phone's request
        $this->getJson('/api/v1/day', ['Authorization' => 'Bearer '.$leftover])->assertUnauthorized()->assertJsonPath('code', 'account_disabled');

        $this->app['auth']->forgetGuards();
        $this->actingAs($this->cashier->refresh())->getJson('/api/v1/day')->assertUnauthorized()->assertJsonPath('code', 'account_disabled');
        $this->actingAs($this->cashier)->getJson('/api/v1/auth/me')->assertUnauthorized();
        // Nor can they sign in again.
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/auth/login', ['username' => 'ravi', 'password' => 'password'])->assertStatus(422);
        $this->assertSame(0, Sale::count());
    }

    // ---- roles ------------------------------------------------------------------------------

    public function test_roles_are_changed_only_by_an_owner_only_with_real_permissions_and_system_roles_keep_their_names(): void
    {
        $manager = $this->userWithRole(RoleName::StoreManager);
        $manager->givePermissionTo(Permission::USERS_MANAGE, Permission::SETTINGS_MANAGE);
        $cashierRole = Role::findByName('cashier', 'web');
        $this->actingAs($manager->refresh());
        $this->getJson('/api/v1/roles')->assertForbidden();
        $this->postJson('/api/v1/roles', ['name' => 'Boss', 'permissions' => Permission::all()])->assertForbidden();
        $this->putJson("/api/v1/roles/{$cashierRole->id}", ['permissions' => Permission::all()])->assertForbidden();
        $this->deleteJson("/api/v1/roles/{$cashierRole->id}")->assertForbidden();
        $this->assertNull(Role::where('name', 'Boss')->first());
        $this->assertFalse($this->cashier->refresh()->can(Permission::USERS_MANAGE));

        $this->actingAs($this->owner);
        $this->postJson('/api/v1/roles', ['name' => 'Helper', 'permissions' => ['sales.create', 'god.mode']])->assertStatus(422)->assertJsonValidationErrors('permissions.1');
        $this->postJson('/api/v1/roles', ['name' => 'Helper', 'permissions' => ['SALES.CREATE']])->assertStatus(422)->assertJsonValidationErrors('permissions.0');
        $this->postJson('/api/v1/roles', ['name' => 'Helper'])->assertStatus(422)->assertJsonValidationErrors('permissions');
        $this->putJson("/api/v1/roles/{$cashierRole->id}", ['permissions' => ['not.a.permission']])->assertStatus(422);
        $this->postJson('/api/v1/roles', ['name' => '<script>', 'permissions' => []])->assertStatus(422)->assertJsonValidationErrors('name');
        $this->postJson('/api/v1/roles', ['name' => 'cashier', 'permissions' => []])->assertStatus(422)->assertJsonValidationErrors('name');
        $this->assertNull(Role::where('name', 'Helper')->first());

        // A system role keeps its name: the request is honoured for permissions only.
        $this->putJson("/api/v1/roles/{$cashierRole->id}", ['name' => 'Cash Boss', 'permissions' => ['sales.create']])->assertOk()->assertJsonPath('name', 'cashier')->assertJsonPath('permissions', ['sales.create']);
        $this->assertNull(Role::where('name', 'Cash Boss')->first());
        $this->assertSame(['sales.create'], $cashierRole->refresh()->permissions->pluck('name')->all());
        $ownerRole = Role::findByName('owner', 'web');
        $this->putJson("/api/v1/roles/{$ownerRole->id}", ['permissions' => ['sales.create']])->assertStatus(409);
        $this->deleteJson("/api/v1/roles/{$ownerRole->id}")->assertStatus(409)->assertJsonPath('code', 'role_builtin');
        $this->assertTrue($this->owner->refresh()->can(Permission::BACKUP_MANAGE));

        // Fixed 2026-12-25: the role name is compared with LOWER(name) and any case variant of a built-in name is refused,
        // so SQLite (the Windows desktop build) and MySQL behave the same.
        $this->postJson('/api/v1/roles', ['name' => 'Owner', 'permissions' => []])->assertStatus(422)->assertJsonValidationErrors('name');
        $this->assertSame(1, Role::whereRaw('LOWER(name) = ?', ['owner'])->count());
    }

    // ---- lists ------------------------------------------------------------------------------

    public function test_list_entries_in_use_cannot_be_removed_recoded_or_pointed_at_a_disabled_schedule(): void
    {
        $five = TaxRate::where('name', 'GST 5%')->firstOrFail();
        $tab = Unit::where('code', 'TAB')->firstOrFail();
        $h = DrugSchedule::where('code', 'H')->firstOrFail();
        $x = DrugSchedule::where('code', 'X')->firstOrFail();
        $this->assertFalse($x->is_enabled);
        $payload = [
            'type' => 'medical', 'name' => 'Crocin 650', 'tax_rate_id' => $five->id, 'base_unit_id' => $tab->id,
            'pack_unit_id' => Unit::where('code', 'STRIP')->value('id'), 'pack_size' => 15,
            'category_id' => Category::where('store_id', $this->owner->store_id)->where('name', 'Tablets & Capsules')->value('id'),
            'mrp_paise' => 3000, 'selling_price_paise' => 3000, 'medicine' => ['drug_schedule_id' => $h->id, 'generic_name' => 'Paracetamol'],
        ];
        $id = $this->keyedPost('/api/v1/products', $payload)->assertCreated()->json('id');

        // There is no way to remove a GST rate at all; it may be switched off, and the product keeps pointing at it.
        $this->deleteJson("/api/v1/master/tax-rates/{$five->id}")->assertStatus(405);
        $this->putJson("/api/v1/master/tax-rates/{$five->id}", ['name' => 'GST 5%', 'rate_percent' => '5', 'kind' => 'taxable', 'is_active' => false])->assertOk()->assertJsonPath('in_use', 1);
        $this->assertSame($five->id, Product::findOrFail($id)->tax_rate_id);
        $this->assertNull(collect($this->getJson('/api/v1/catalog/options')->json('tax_rates'))->firstWhere('id', $five->id));
        // A product cannot be saved onto a rate that is switched off; one already on it may still be edited.
        $this->keyedPost('/api/v1/products', ['name' => 'Another'] + $payload)->assertStatus(422)->assertJsonValidationErrors('tax_rate_id');

        $this->deleteJson("/api/v1/master/units/{$tab->id}")->assertStatus(409)->assertJsonPath('code', 'in_use');
        $this->putJson("/api/v1/master/units/{$tab->id}", ['code' => 'TBL', 'name' => 'Tablet'])->assertStatus(422)->assertJsonValidationErrors('code');
        $this->putJson("/api/v1/master/units/{$tab->id}", ['code' => ' tab ', 'name' => 'Tablet (unit)'])->assertOk()->assertJsonPath('code', 'TAB');
        $this->assertSame('TAB', $tab->refresh()->code);
        $this->putJson("/api/v1/master/schedules/{$h->id}", ['code' => 'HH', 'name' => 'Schedule H'])->assertStatus(422)->assertJsonValidationErrors('code');

        // A disabled schedule cannot be given to a medicine, new or existing.
        $this->putJson("/api/v1/master/tax-rates/{$five->id}", ['name' => 'GST 5%', 'rate_percent' => '5', 'kind' => 'taxable', 'is_active' => true])->assertOk();
        $this->keyedPost('/api/v1/products', ['name' => 'Alprax'] + array_replace_recursive($payload, ['medicine' => ['drug_schedule_id' => $x->id]]))
            ->assertStatus(422)->assertJsonValidationErrors('medicine.drug_schedule_id');
        $this->putJson("/api/v1/products/{$id}", array_replace_recursive($payload, ['medicine' => ['drug_schedule_id' => $x->id]]))
            ->assertStatus(422)->assertJsonValidationErrors('medicine.drug_schedule_id');
        $this->assertSame($h->id, Product::findOrFail($id)->medicine->drug_schedule_id);
        $this->assertSame(1, Product::count() - 1); // only the soap and Crocin exist
    }

    // ---- doctors ----------------------------------------------------------------------------

    public function test_editing_or_hiding_a_doctor_leaves_earlier_prescription_copies_as_they_were(): void
    {
        $pharmacist = $this->userWithRole(RoleName::Pharmacist, ['is_pharmacist' => true]);
        $medicine = app(SaveProduct::class)->handle($this->owner, [
            'type' => 'medical', 'name' => 'Taxim-O 200', 'hsn_code' => '3004', 'tax_rate_id' => TaxRate::where('name', 'GST 5%')->value('id'),
            'base_unit_id' => Unit::where('code', 'TAB')->value('id'), 'pack_unit_id' => Unit::where('code', 'STRIP')->value('id'), 'pack_size' => 10,
            'mrp_paise' => 10000, 'selling_price_paise' => 10000,
            'medicine' => ['generic_name' => 'Cefixime', 'drug_schedule_id' => DrugSchedule::where('code', 'H1')->value('id')],
        ]);
        app(AddOpeningStock::class)->handle($this->owner, $medicine, [['qty' => 20, 'cost_paise' => 8000, 'batch_no' => 'B9', 'expiry_date' => '2028-01-31']]);

        $this->actingAs($pharmacist);
        $doctorId = $this->keyedPost('/api/v1/doctors', ['name' => 'Dr. Meena Joshi', 'reg_no' => 'MMC-777', 'clinic' => 'Joshi Clinic', 'address' => 'Kalyan'])->assertCreated()->json('id');
        $sell = fn () => $this->postJson('/api/v1/sales', [
            'ulid' => (string) Str::ulid(),
            'lines' => [['product_id' => $medicine->id, 'unit' => 'pack', 'qty' => 1, 'batch_id' => null, 'discount_percent' => 0]],
            'payments' => [['method' => 'cash', 'amount_paise' => 10000]],
            'prescription' => ['doctor_id' => $doctorId, 'patient_name' => 'Ramesh Patil', 'patient_address' => 'Khadavli'],
        ]);
        $sell()->assertCreated()->assertJsonPath('prescription.prescriber_name', 'Dr. Meena Joshi')->assertJsonPath('prescription.prescriber_address', 'Joshi Clinic, Kalyan');

        $this->putJson("/api/v1/doctors/{$doctorId}", ['name' => 'Dr. M. Joshi-Kulkarni', 'reg_no' => 'MMC-999', 'clinic' => 'New Clinic', 'address' => 'Dombivli'])
            ->assertOk()->assertJsonPath('reg_no', 'MMC-999');
        $copy = Prescription::sole();
        $this->assertSame('Dr. Meena Joshi', $copy->prescriber_name);
        $this->assertSame('MMC-777', $copy->prescriber_reg_no);
        $this->assertSame('Joshi Clinic, Kalyan', $copy->prescriber_address);
        $this->assertSame($doctorId, $copy->doctor_id);
        $this->assertSame(1, AuditLog::where('action', 'doctors.updated')->count());

        // The next bill takes the doctor as they are now; a hidden doctor cannot be picked at all, and the copies stay.
        $sell()->assertCreated()->assertJsonPath('prescription.prescriber_name', 'Dr. M. Joshi-Kulkarni')->assertJsonPath('prescription.prescriber_reg_no', 'MMC-999');
        $this->putJson("/api/v1/doctors/{$doctorId}", ['name' => 'Dr. M. Joshi-Kulkarni', 'is_active' => false])->assertOk()->assertJsonPath('is_active', false);
        $sell()->assertStatus(409)->assertJsonPath('code', 'doctor_missing');
        $this->assertSame(['Dr. Meena Joshi', 'Dr. M. Joshi-Kulkarni'], Prescription::orderBy('serial_no')->pluck('prescriber_name')->all());
        $this->assertSame(2, Prescription::count());
        // A doctor of another shop is out of reach for editing.
        $other = $this->userWithRole(RoleName::Owner);
        $other->forceFill(['store_id' => Store::create(['name' => 'Other'])->id])->save();
        $this->actingAs($other->refresh())->putJson("/api/v1/doctors/{$doctorId}", ['name' => 'Hijack'])->assertNotFound();
        $this->assertSame('Dr. M. Joshi-Kulkarni', Doctor::findOrFail($doctorId)->name);
    }

    // ---- backups (HTTP side only: nothing here writes an archive) -----------------------------

    public function test_backups_are_out_of_reach_without_backup_manage_and_restore_is_owner_only(): void
    {
        $backup = Backup::create([
            'store_id' => $this->owner->store_id, 'kind' => 'manual', 'file_name' => 'aushvan-2026-11-27.zip', 'local_path' => null,
            'size_bytes' => 1, 'sha256' => str_repeat('a', 64), 'status' => 'verified', 'manifest' => ['counts' => []], 'created_by' => $this->owner->id, 'verified_at' => now(),
        ]);
        foreach ([RoleName::Cashier, RoleName::Pharmacist, RoleName::StoreManager] as $role) {
            $user = $this->userWithRole($role);
            $this->actingAs($user);
            $this->getJson('/api/v1/backups')->assertForbidden();
            $this->keyedPost('/api/v1/backups')->assertForbidden();
            $this->postJson('/api/v1/backups/auto')->assertForbidden();
            $this->putJson('/api/v1/backups/folder', ['folder' => sys_get_temp_dir()])->assertForbidden();
            $this->getJson("/api/v1/backups/{$backup->id}/download")->assertForbidden();
            $this->postJson("/api/v1/backups/{$backup->id}/restore", ['password' => 'password', 'confirm' => 'RESTORE'])->assertForbidden();
        }
        $this->assertSame(1, Backup::count());
        $this->assertSame(0, AuditLog::whereIn('action', ['backup.created', 'backup.downloaded', 'backup.restored', 'backup.folder_changed'])->count());

        // A manager who was given backup.manage may look and download, but never restore: that is the owner's alone.
        $manager = $this->userWithRole(RoleName::StoreManager);
        $manager->givePermissionTo(Permission::BACKUP_MANAGE);
        $this->actingAs($manager->refresh());
        $this->getJson('/api/v1/backups')->assertOk()->assertJsonCount(1, 'backups');
        $this->getJson("/api/v1/backups/{$backup->id}/download")->assertStatus(409)->assertJsonPath('code', 'backup_file_gone');
        $this->postJson("/api/v1/backups/{$backup->id}/restore", ['password' => 'password', 'confirm' => 'RESTORE'])->assertForbidden();
        // The owner of another shop sees nothing of this one.
        $stranger = $this->userWithRole(RoleName::Owner);
        $stranger->forceFill(['store_id' => Store::create(['name' => 'Other'])->id])->save();
        $this->actingAs($stranger->refresh());
        $this->getJson("/api/v1/backups/{$backup->id}/download")->assertNotFound();
        $this->postJson("/api/v1/backups/{$backup->id}/restore", ['password' => 'password', 'confirm' => 'RESTORE'])->assertNotFound();
        $this->assertSame(0, AuditLog::where('action', 'backup.restored')->count());
    }

    public function test_a_backup_folder_inside_the_program_on_a_missing_drive_or_spelled_relative_is_refused_with_a_translated_code(): void
    {
        $missingDrive = null;
        foreach (range('Z', 'H') as $letter) {
            if (! @is_dir($letter.':\\')) {
                $missingDrive = $letter;
                break;
            }
        }
        $public = public_path();
        $cases = [
            'backups' => 'backup_folder_not_absolute',
            'AUSHVAN Backups\\usb' => 'backup_folder_not_absolute',
            dirname($public).DIRECTORY_SEPARATOR.'nothere'.DIRECTORY_SEPARATOR.'..'.DIRECTORY_SEPARATOR.basename($public) => 'backup_folder_inside_app',
            $public.DIRECTORY_SEPARATOR.'..'.DIRECTORY_SEPARATOR.'storage'.DIRECTORY_SEPARATOR.'app' => 'backup_folder_inside_app',
            base_path() => 'backup_folder_inside_app',
            sys_get_temp_dir().DIRECTORY_SEPARATOR.'aushvan-nothere-'.bin2hex(random_bytes(4)).DIRECTORY_SEPARATOR.'deeper'.DIRECTORY_SEPARATOR.'still' => 'backup_folder_unreachable',
        ];
        if ($missingDrive !== null) {
            $cases[$missingDrive.':\\AUSHVAN Backups'] = 'backup_folder_unreachable';
        }
        foreach ($cases as $folder => $code) {
            $this->putJson('/api/v1/backups/folder', ['folder' => $folder])->assertStatus(422)->assertJsonPath('errors.folder.0', $code);
        }
        $this->putJson('/api/v1/backups/folder', ['folder' => str_repeat('x', 256)])->assertStatus(422)->assertJsonValidationErrors('folder');

        // Each refusal code has words in all three languages.
        foreach (['en', 'mr', 'hi'] as $lang) {
            $errors = json_decode(file_get_contents(resource_path("js/locales/{$lang}.json")), true)['errors'];
            foreach (array_unique(array_values($cases)) as $code) {
                $this->assertArrayHasKey($code, $errors, "{$lang} errors.{$code}");
                $this->assertNotSame('', trim($errors[$code]));
            }
        }
        $this->assertNull($this->owner->store->refresh()->setting('backup_folder'));
        $this->assertSame(0, AuditLog::where('action', 'backup.folder_changed')->count());
        $this->getJson('/api/v1/backups')->assertOk()->assertJsonPath('status.folder', null)->assertJsonPath('status.folder_ok', false);
    }
}
