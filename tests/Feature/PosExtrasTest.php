<?php

namespace Tests\Feature;

use App\Actions\AddOpeningStock;
use App\Actions\SaveProduct;
use App\Enums\RoleName;
use App\Models\HeldBill;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Store;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Discount limits, price override and bills on hold (PRODUCT_REQUIREMENTS B6, B10). */
class PosExtrasTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $cashier;

    private Product $soap;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-09 10:00', 'Asia/Kolkata'));
        $this->owner = $this->userWithRole(RoleName::Owner);
        $this->cashier = $this->userWithRole(RoleName::Cashier);
        $this->soap = app(SaveProduct::class)->handle($this->owner, [
            'type' => 'general', 'name' => 'Dettol Soap', 'tax_rate_id' => TaxRate::where('name', 'GST 18%')->value('id'),
            'base_unit_id' => Unit::where('code', 'PCS')->value('id'), 'mrp_paise' => 5000, 'selling_price_paise' => 4900,
        ]);
        app(AddOpeningStock::class)->handle($this->owner, $this->soap, [['qty' => 20, 'cost_paise' => 4000, 'mrp_paise' => 5000, 'selling_price_paise' => 4900]]);
        $this->actingAs($this->cashier);
    }

    private function line(array $extra = []): array
    {
        return ['product_id' => $this->soap->id, 'qty' => 2] + $extra;
    }

    public function test_a_cashier_may_not_discount_until_the_shop_sets_a_limit(): void
    {
        $this->postJson('/api/v1/sales/preview', ['lines' => [$this->line(['discount_percent' => 5])]])
            ->assertStatus(409)->assertJsonPath('code', 'discount_not_allowed');
        $this->assertEquals(0, $this->getJson('/api/v1/auth/me')->json('discount_limit_percent'));
    }

    public function test_a_cashier_may_discount_up_to_the_shop_limit_and_not_more(): void
    {
        $this->owner->store->putSetting('max_discount_percent', 10);

        $this->getJson('/api/v1/auth/me')->assertJsonPath('discount_limit_percent', 10);
        $this->postJson('/api/v1/sales/preview', ['lines' => [$this->line(['discount_percent' => 10])]])
            ->assertOk()->assertJsonPath('totals.discount_paise', 980); // 10% of 2 × 49.00
        $this->postJson('/api/v1/sales/preview', ['lines' => [$this->line(['discount_percent' => 10.5])]])
            ->assertStatus(409)->assertJsonPath('code', 'discount_over_limit')->assertJsonPath('limit_percent', 10);
        // The bill itself is refused the same way: the preview is not the only gate.
        $this->postJson('/api/v1/sales', ['ulid' => (string) Str::ulid(), 'lines' => [$this->line(['discount_percent' => 50])], 'payments' => [['method' => 'cash', 'amount_paise' => 4900]]])
            ->assertStatus(409)->assertJsonPath('code', 'discount_over_limit');
        $this->assertSame(0, Sale::count());
    }

    public function test_the_discount_permission_allows_any_discount(): void
    {
        $this->cashier->givePermissionTo('sales.discount_override');

        $this->getJson('/api/v1/auth/me')->assertJsonPath('discount_limit_percent', 100);
        $this->postJson('/api/v1/sales/preview', ['lines' => [$this->line(['discount_percent' => 50])]])
            ->assertOk()->assertJsonPath('totals.discount_paise', 4900);
    }

    public function test_a_typed_price_needs_the_price_permission(): void
    {
        $this->postJson('/api/v1/sales/preview', ['lines' => [$this->line(['price_paise' => 4500])]])
            ->assertStatus(409)->assertJsonPath('code', 'price_override_not_allowed');
    }

    public function test_a_typed_price_is_used_for_the_bill_and_never_above_mrp(): void
    {
        $this->cashier->givePermissionTo('sales.price_override');

        $this->postJson('/api/v1/sales/preview', ['lines' => [$this->line(['price_paise' => 5001])]])
            ->assertOk()->assertJsonPath('errors.0.code', 'price_above_mrp')->assertJsonPath('errors.0.mrp_paise', 5000);

        $bill = $this->postJson('/api/v1/sales', [
            'ulid' => (string) Str::ulid(),
            'lines' => [$this->line(['price_paise' => 4500])],
            'payments' => [['method' => 'cash', 'amount_paise' => 9000]],
        ])->assertCreated();

        $bill->assertJsonPath('totals.total_paise', 9000)
            ->assertJsonPath('items.0.pack_price_paise', 4500)
            ->assertJsonPath('items.0.mrp_paise', 5000)
            ->assertJsonPath('items.0.gross_paise', 9000);
        // The product's own price is untouched: the change was for this bill only.
        $this->assertSame(4900, $this->soap->fresh()->selling_price_paise);
        $this->assertSame(18, (int) $this->soap->fresh()->batches()->sum('qty_sellable')); // MariaDB sums to a string
    }

    public function test_a_price_of_zero_or_a_fraction_is_refused_by_validation(): void
    {
        $this->cashier->givePermissionTo('sales.price_override');
        $this->postJson('/api/v1/sales/preview', ['lines' => [$this->line(['price_paise' => 0])]])->assertStatus(422);
        $this->postJson('/api/v1/sales/preview', ['lines' => [$this->line(['price_paise' => 45.5])]])->assertStatus(422);
    }

    public function test_hold_list_resume_and_delete_a_bill(): void
    {
        $held = $this->postJson('/api/v1/held-bills', [
            'label' => 'Patil kaka',
            'lines' => [$this->line(['unit' => 'pack', 'discount_percent' => 5, 'price_paise' => 4500, 'ignored' => 'x'])],
        ])->assertCreated()->json();

        $this->assertSame('Patil kaka', $held['label']);
        $this->assertSame(
            ['product_id' => $this->soap->id, 'unit' => 'pack', 'qty' => 2, 'batch_id' => null, 'discount_percent' => '5', 'price_paise' => 4500],
            HeldBill::find($held['id'])->lines[0],
        );

        // Another user of the same shop sees and resumes it.
        $this->actingAs($this->owner);
        $this->getJson('/api/v1/held-bills')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.label', 'Patil kaka')->assertJsonPath('data.0.items', 1)
            ->assertJsonPath('data.0.held_by', $this->cashier->name);
        $this->getJson('/api/v1/held-bills/'.$held['id'])->assertOk()
            ->assertJsonPath('lines.0.qty', 2)->assertJsonPath('lines.0.price_paise', 4500)
            ->assertJsonPath('lines.0.product.name', 'Dettol Soap')->assertJsonPath('lines.0.product.stock_qty', 20)
            ->assertJsonPath('dropped', []);
        $this->deleteJson('/api/v1/held-bills/'.$held['id'])->assertNoContent();
        $this->getJson('/api/v1/held-bills/'.$held['id'])->assertNotFound();
    }

    public function test_a_held_bill_drops_products_no_longer_on_sale_and_says_so(): void
    {
        $id = $this->postJson('/api/v1/held-bills', ['label' => 'Later', 'lines' => [$this->line()]])->assertCreated()->json('id');
        $this->soap->update(['is_active' => false]);

        $this->getJson('/api/v1/held-bills/'.$id)->assertOk()->assertJsonPath('lines', [])->assertJsonPath('dropped.0', 'Dettol Soap');
    }

    public function test_held_bills_belong_to_their_shop(): void
    {
        $id = $this->postJson('/api/v1/held-bills', ['label' => 'Ours', 'lines' => [$this->line()]])->assertCreated()->json('id');

        $otherShop = $this->userWithRole(RoleName::Owner);
        $otherShop->update(['store_id' => Store::create(['name' => 'Other Shop'])->id]);
        $otherShop->unsetRelation('store');
        $this->actingAs($otherShop);
        $this->getJson('/api/v1/held-bills')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/held-bills/'.$id)->assertNotFound();
        $this->deleteJson('/api/v1/held-bills/'.$id)->assertNotFound();
        $this->assertSame(1, HeldBill::count());
    }

    public function test_holding_needs_the_billing_permission_and_a_label(): void
    {
        $this->postJson('/api/v1/held-bills', ['label' => '', 'lines' => [$this->line()]])->assertStatus(422);
        $this->postJson('/api/v1/held-bills', ['label' => 'x', 'lines' => []])->assertStatus(422);

        $this->actingAs($this->userWithRole(RoleName::StoreManager));
        $this->postJson('/api/v1/held-bills', ['label' => 'x', 'lines' => [$this->line()]])->assertForbidden();
        $this->getJson('/api/v1/held-bills')->assertForbidden();
    }
}
