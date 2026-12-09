<?php

namespace Tests\Feature;

use App\Enums\RoleName;
use App\Models\Category;
use App\Models\DrugSchedule;
use App\Models\Product;
use App\Models\Store;
use App\Models\TaxRate;
use App\Models\Unit;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Settings → Lists: categories, units, GST rates and drug schedules. */
class MasterDataTest extends TestCase
{
    use RefreshDatabase;

    private function owner()
    {
        $owner = $this->userWithRole(RoleName::Owner);
        (new ReferenceDataSeeder)->run();

        return $owner;
    }

    /** A product on the given tax rate, unit, category and schedule. */
    private function productUsing($owner, array $overrides = []): Product
    {
        $payload = [
            'type' => 'medical',
            'name' => 'Crocin 650',
            'tax_rate_id' => TaxRate::where('name', 'GST 5%')->value('id'),
            'base_unit_id' => Unit::where('code', 'TAB')->value('id'),
            'pack_unit_id' => Unit::where('code', 'STRIP')->value('id'),
            'pack_size' => 15,
            'category_id' => Category::where('store_id', $owner->store_id)->where('name', 'Tablets & Capsules')->value('id'),
            'mrp_paise' => 3000,
            'selling_price_paise' => 3000,
            'medicine' => ['drug_schedule_id' => DrugSchedule::where('code', 'H')->value('id'), 'generic_name' => 'Paracetamol'],
        ] + $overrides;
        $response = $this->actingAs($owner)->withHeader('Idempotency-Key', '01JCAAAAAAAAAAAAAAAAAAAAA1')->postJson('/api/v1/products', $payload);
        $response->assertCreated();

        return Product::findOrFail($response->json('id'));
    }

    public function test_the_lists_need_the_settings_permission(): void
    {
        $this->owner();
        $cashier = $this->userWithRole(RoleName::Cashier);
        $this->actingAs($cashier)->getJson('/api/v1/master')->assertForbidden();
        $this->actingAs($cashier)->postJson('/api/v1/master/units', ['code' => 'PAIR', 'name' => 'Pair'])->assertForbidden();
    }

    public function test_owner_sees_every_list_with_use_counts_and_adds_a_category(): void
    {
        $owner = $this->owner();
        $this->productUsing($owner);

        $lists = $this->actingAs($owner)->getJson('/api/v1/master')->assertOk()->json();
        $this->assertCount(15, $lists['categories']);
        $this->assertSame(1, collect($lists['categories'])->firstWhere('name', 'Tablets & Capsules')['in_use']);
        $this->assertSame(1, collect($lists['units'])->firstWhere('code', 'TAB')['in_use']);
        $this->assertSame(1, collect($lists['units'])->firstWhere('code', 'STRIP')['in_use']);
        $this->assertSame(0, collect($lists['units'])->firstWhere('code', 'KG')['in_use']);
        $this->assertSame(1, collect($lists['tax_rates'])->firstWhere('name', 'GST 5%')['in_use']);
        $this->assertSame(1, collect($lists['drug_schedules'])->firstWhere('code', 'H')['in_use']);
        // Disabled schedules and inactive rates are listed here (the product form hides them).
        $this->assertFalse(collect($lists['drug_schedules'])->firstWhere('code', 'X')['is_enabled']);

        $this->actingAs($owner)->withHeader('Idempotency-Key', '01JCAAAAAAAAAAAAAAAAAAAAB1')
            ->postJson('/api/v1/master/categories', ['name' => ' Ayurvedic ', 'name_local' => 'आयुर्वेदिक', 'scope' => 'medical'])
            ->assertCreated()->assertJson(['name' => 'Ayurvedic', 'scope' => 'medical', 'in_use' => 0]);
        // Same name in another case is refused; the list is per shop.
        $this->actingAs($owner)->withHeader('Idempotency-Key', '01JCAAAAAAAAAAAAAAAAAAAAB2')
            ->postJson('/api/v1/master/categories', ['name' => 'ayurvedic', 'scope' => 'both'])
            ->assertUnprocessable()->assertJsonValidationErrors(['name']);
        $this->assertSame(16, Category::where('store_id', $owner->store_id)->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'master.category_created']);
    }

    public function test_a_used_category_or_unit_cannot_be_removed_but_an_unused_one_can(): void
    {
        $owner = $this->owner();
        $this->productUsing($owner);
        $used = Category::where('store_id', $owner->store_id)->where('name', 'Tablets & Capsules')->firstOrFail();
        $unused = Category::where('store_id', $owner->store_id)->where('name', 'Stationery')->firstOrFail();

        $this->actingAs($owner)->deleteJson("/api/v1/master/categories/{$used->id}")->assertStatus(409)->assertJson(['code' => 'in_use', 'count' => 1]);
        $this->actingAs($owner)->deleteJson("/api/v1/master/categories/{$unused->id}")->assertNoContent();
        $this->assertSoftDeleted('categories', ['id' => $unused->id]);
        $this->assertNotNull(Category::find($used->id));

        $tab = Unit::where('code', 'TAB')->firstOrFail();
        $kg = Unit::where('code', 'KG')->firstOrFail();
        $this->actingAs($owner)->deleteJson("/api/v1/master/units/{$tab->id}")->assertStatus(409)->assertJson(['code' => 'in_use']);
        // Its code is frozen too; the names may change.
        $this->actingAs($owner)->putJson("/api/v1/master/units/{$tab->id}", ['code' => 'TABS', 'name' => 'Tablet'])->assertUnprocessable()->assertJsonValidationErrors(['code']);
        $this->actingAs($owner)->putJson("/api/v1/master/units/{$tab->id}", ['code' => 'tab', 'name' => 'Tablet', 'name_local' => 'टॅबलेट'])->assertOk()->assertJson(['code' => 'TAB', 'name_local' => 'टॅबलेट', 'in_use' => 1]);
        $this->actingAs($owner)->deleteJson("/api/v1/master/units/{$kg->id}")->assertNoContent();
        $this->assertDatabaseMissing('units', ['code' => 'KG']);
    }

    public function test_a_category_of_another_shop_is_not_found(): void
    {
        $owner = $this->owner();
        $other = Store::create(['name' => 'Other Shop']);
        $foreign = Category::create(['store_id' => $other->id, 'name' => 'Theirs', 'scope' => 'both']);

        $this->actingAs($owner)->putJson("/api/v1/master/categories/{$foreign->id}", ['name' => 'Mine', 'scope' => 'both'])->assertNotFound();
        $this->actingAs($owner)->deleteJson("/api/v1/master/categories/{$foreign->id}")->assertNotFound();
        $this->assertSame('Theirs', $foreign->fresh()->name);
    }

    public function test_units_need_a_short_unique_code(): void
    {
        $owner = $this->owner();
        $post = fn (array $body, string $key) => $this->actingAs($owner)->withHeader('Idempotency-Key', $key)->postJson('/api/v1/master/units', $body);

        $post(['code' => 'pair', 'name' => 'Pair'], '01JCAAAAAAAAAAAAAAAAAAAAC1')->assertCreated()->assertJson(['code' => 'PAIR']);
        $post(['code' => 'PAIR', 'name' => 'Pair again'], '01JCAAAAAAAAAAAAAAAAAAAAC2')->assertUnprocessable()->assertJsonValidationErrors(['code']);
        $post(['code' => 'TOO-LONG-CODE', 'name' => 'x'], '01JCAAAAAAAAAAAAAAAAAAAAC3')->assertUnprocessable()->assertJsonValidationErrors(['code']);
        $post(['code' => 'OK', 'name' => ''], '01JCAAAAAAAAAAAAAAAAAAAAC4')->assertUnprocessable()->assertJsonValidationErrors(['name']);
    }

    public function test_gst_rates_are_validated_and_the_last_active_one_stays_on(): void
    {
        $owner = $this->owner();
        $post = fn (array $body, string $key) => $this->actingAs($owner)->withHeader('Idempotency-Key', $key)->postJson('/api/v1/master/tax-rates', $body);

        $post(['name' => 'GST 12%', 'rate_percent' => '12', 'kind' => 'taxable'], '01JCAAAAAAAAAAAAAAAAAAAAD1')
            ->assertCreated()->assertJson(['name' => 'GST 12%', 'rate_percent' => '12.00', 'cess_percent' => '0.00', 'kind' => 'taxable', 'is_active' => true]);
        $post(['name' => 'GST 12%', 'rate_percent' => '12', 'kind' => 'taxable'], '01JCAAAAAAAAAAAAAAAAAAAAD2')->assertUnprocessable()->assertJsonValidationErrors(['name']);
        $post(['name' => 'Odd', 'rate_percent' => '12.345', 'kind' => 'taxable'], '01JCAAAAAAAAAAAAAAAAAAAAD3')->assertUnprocessable()->assertJsonValidationErrors(['rate_percent']);
        $post(['name' => 'Odd', 'rate_percent' => '101', 'kind' => 'taxable'], '01JCAAAAAAAAAAAAAAAAAAAAD4')->assertUnprocessable()->assertJsonValidationErrors(['rate_percent']);
        $post(['name' => 'Odd', 'rate_percent' => '5', 'kind' => 'exempt'], '01JCAAAAAAAAAAAAAAAAAAAAD5')->assertUnprocessable()->assertJsonValidationErrors(['rate_percent']);
        $post(['name' => 'Odd', 'rate_percent' => '5', 'kind' => 'vat'], '01JCAAAAAAAAAAAAAAAAAAAAD6')->assertUnprocessable()->assertJsonValidationErrors(['kind']);

        // A changed percentage is stored as given (future bills); products keep pointing at the rate.
        $this->productUsing($owner);
        $five = TaxRate::where('name', 'GST 5%')->firstOrFail();
        $this->actingAs($owner)->putJson("/api/v1/master/tax-rates/{$five->id}", ['name' => 'GST 5%', 'rate_percent' => '5', 'cess_percent' => '1.5', 'kind' => 'taxable', 'is_active' => true])
            ->assertOk()->assertJson(['cess_percent' => '1.50', 'in_use' => 1]);

        // Switching every rate off is refused for the last one.
        foreach (TaxRate::where('id', '!=', $five->id)->get() as $rate) {
            $this->actingAs($owner)->putJson("/api/v1/master/tax-rates/{$rate->id}", ['name' => $rate->name, 'rate_percent' => $rate->rate_percent, 'cess_percent' => $rate->cess_percent, 'kind' => $rate->kind, 'is_active' => false])->assertOk();
        }
        $this->actingAs($owner)->putJson("/api/v1/master/tax-rates/{$five->id}", ['name' => 'GST 5%', 'rate_percent' => '5', 'kind' => 'taxable', 'is_active' => false])
            ->assertStatus(409)->assertJson(['code' => 'last_active_rate']);
        $this->assertTrue($five->fresh()->is_active);
        // The product form offers only the active rate now.
        $this->assertCount(1, $this->actingAs($owner)->getJson('/api/v1/catalog/options')->json('tax_rates'));
    }

    public function test_schedules_keep_their_code_once_used_and_prescription_implies_doctor_and_patient(): void
    {
        $owner = $this->owner();
        $this->productUsing($owner);
        $h = DrugSchedule::where('code', 'H')->firstOrFail();

        $this->actingAs($owner)->putJson("/api/v1/master/schedules/{$h->id}", ['code' => 'H2', 'name' => 'Schedule H'])->assertUnprocessable()->assertJsonValidationErrors(['code']);
        $this->actingAs($owner)->putJson("/api/v1/master/schedules/{$h->id}", ['code' => 'H', 'name' => 'Schedule H (Rx)', 'warning_text' => '  Prescription only.  '])
            ->assertOk()->assertJson(['name' => 'Schedule H (Rx)', 'warning_text' => 'Prescription only.', 'requires_prescription' => true, 'requires_pharmacist' => true, 'in_use' => 1]);

        $created = $this->actingAs($owner)->withHeader('Idempotency-Key', '01JCAAAAAAAAAAAAAAAAAAAAE1')
            ->postJson('/api/v1/master/schedules', ['code' => 'g', 'name' => 'Schedule G', 'requires_prescription' => true, 'requires_register' => true, 'register_retention_years' => 5])
            ->assertCreated()->assertJson(['code' => 'G', 'requires_prescription' => true, 'requires_prescriber' => true, 'requires_patient' => true, 'requires_register' => true, 'register_retention_years' => 5, 'is_enabled' => true]);
        $this->actingAs($owner)->withHeader('Idempotency-Key', '01JCAAAAAAAAAAAAAAAAAAAAE2')
            ->postJson('/api/v1/master/schedules', ['code' => 'G', 'name' => 'Again'])->assertUnprocessable()->assertJsonValidationErrors(['code']);

        // Switching Schedule X on makes it appear on the medicine form.
        $x = DrugSchedule::where('code', 'X')->firstOrFail();
        $this->assertNull(collect($this->actingAs($owner)->getJson('/api/v1/catalog/options')->json('drug_schedules'))->firstWhere('code', 'X'));
        $this->actingAs($owner)->putJson("/api/v1/master/schedules/{$x->id}", ['code' => 'X', 'name' => $x->name, 'is_enabled' => true])->assertOk()->assertJson(['is_enabled' => true, 'requires_register' => true]);
        $this->assertNotNull(collect($this->actingAs($owner)->getJson('/api/v1/catalog/options')->json('drug_schedules'))->firstWhere('code', 'X'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'master.schedule_updated']);
        $this->assertSame('G', DrugSchedule::find($created->json('id'))->code);
    }
}
