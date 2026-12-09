<?php

namespace Tests\Feature\Procurement;

use App\Models\User;
use App\Modules\Access\Models\OrgScopeAssignment;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Company;
use App\Modules\Organization\Models\Country;
use App\Modules\Organization\Models\Currency;
use App\Modules\Organization\Models\Region;
use App\Modules\Procurement\Models\Product;
use App\Modules\Procurement\Models\ProductCategory;
use App\Modules\Procurement\Models\Supplier;
use App\Modules\Procurement\Models\UnitOfMeasure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class SupplierQuoteTest extends TestCase
{
    use RefreshDatabase;

    private Branch $jeddah;

    private Branch $riyadh;

    private Currency $usd;

    private Currency $aed;

    private Product $rice;

    private Product $sugar;

    private Supplier $alpha;

    private Supplier $beta;

    private User $officer;

    protected function setUp(): void
    {
        parent::setUp();

        $region = Region::create(['code' => 'MEA', 'name' => 'Middle East']);
        $country = Country::create(['iso2' => 'SA', 'iso3' => 'SAU', 'name' => 'Saudi Arabia', 'region_id' => $region->id]);
        $company = Company::create(['region_id' => $region->id, 'country_id' => $country->id, 'name' => 'KSA Co']);
        $this->jeddah = Branch::create(['company_id' => $company->id, 'country_id' => $country->id, 'name' => 'Jeddah', 'code' => 'JED', 'type' => 'branch']);
        $this->riyadh = Branch::create(['company_id' => $company->id, 'country_id' => $country->id, 'name' => 'Riyadh', 'code' => 'RUH', 'type' => 'branch']);
        $this->usd = Currency::create(['code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$', 'exchange_rate_to_sar' => 3.75]);
        $this->aed = Currency::create(['code' => 'AED', 'name' => 'UAE Dirham', 'symbol' => 'AED', 'exchange_rate_to_sar' => 1.02]);

        $category = ProductCategory::create(['code' => 'GRAINS', 'name' => 'Grains']);
        $uom = UnitOfMeasure::create(['code' => 'KG', 'name' => 'Kilogram']);
        $this->rice = Product::create(['category_id' => $category->id, 'sku' => 'RICE', 'name' => 'Basmati Rice', 'default_uom_id' => $uom->id]);
        $this->sugar = Product::create(['category_id' => $category->id, 'sku' => 'SUGAR', 'name' => 'White Sugar', 'default_uom_id' => $uom->id]);
        $this->alpha = Supplier::create(['code' => 'ALP', 'name' => 'Alpha Foods']);
        $this->beta = Supplier::create(['code' => 'BET', 'name' => 'Beta Trading']);

        $this->officer = User::factory()->create(['branch_id' => $this->jeddah->id]);
        $this->officer->givePermissionTo(Permission::findOrCreate('quotes.view', 'web'));
        $this->officer->givePermissionTo(Permission::findOrCreate('quotes.manage', 'web'));
        OrgScopeAssignment::create(['user_id' => $this->officer->id, 'scope_type' => 'branch', 'scope_id' => $this->jeddah->id]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(Supplier $supplier, array $overrides = [], ?array $items = null): array
    {
        return [
            'branch_id' => $this->jeddah->id,
            'supplier_id' => $supplier->id,
            'quoted_at' => today()->toDateString(),
            'channel' => 'WHATSAPP',
            'currency_id' => $this->usd->id,
            'incoterm' => 'CIF',
            'items' => $items ?? [['product_id' => $this->rice->id, 'price' => 800, 'price_basis' => 'PER_MT']],
            ...$overrides,
        ];
    }

    private function quote(Supplier $supplier, array $overrides = [], ?array $items = null): int
    {
        return $this->postJson('/api/v1/supplier-quotes', $this->payload($supplier, $overrides, $items))->assertCreated()->json('data.id');
    }

    public function test_a_quote_with_several_items_is_recorded_with_the_rate_snapshot(): void
    {
        Sanctum::actingAs($this->officer);

        $response = $this->postJson('/api/v1/supplier-quotes', $this->payload($this->alpha, [
            'contact_person' => 'Mr Khan', 'valid_until' => today()->addDays(7)->toDateString(), 'reference' => 'WA group "Rice"',
        ], [
            ['product_id' => $this->rice->id, 'price' => 800, 'price_basis' => 'PER_MT', 'cost_sar' => 2800],
            ['product_id' => $this->sugar->id, 'price' => 520.5, 'price_basis' => 'PER_MT'],
        ]))->assertCreated();

        $response->assertJsonPath('data.supplier.name', 'Alpha Foods')
            ->assertJsonPath('data.channel', 'WHATSAPP')
            ->assertJsonPath('data.currency.code', 'USD')
            // The rate was left out, so today's USD rate is frozen onto the quote.
            ->assertJsonPath('data.exchange_rate_to_sar', '3.750000')
            ->assertJsonPath('data.is_valid', true)
            ->assertJsonCount(2, 'data.items');

        $this->assertDatabaseCount('supplier_quote_items', 2);
        $this->assertDatabaseHas('supplier_quote_items', ['product_id' => $this->rice->id, 'cost_sar' => '2800.0000']);
        $this->assertDatabaseHas('supplier_quotes', ['supplier_id' => $this->alpha->id, 'created_by' => $this->officer->id]);
    }

    public function test_the_quote_needs_a_supplier_channel_and_at_least_one_priced_item(): void
    {
        Sanctum::actingAs($this->officer);

        $this->postJson('/api/v1/supplier-quotes', $this->payload($this->alpha, ['channel' => 'CARRIER_PIGEON'], []))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['channel', 'items']);

        $this->postJson('/api/v1/supplier-quotes', $this->payload($this->alpha, [], [['product_id' => $this->rice->id, 'price' => 0, 'price_basis' => 'PER_MT']]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items.0.price']);

        $this->postJson('/api/v1/supplier-quotes', $this->payload($this->alpha, ['quoted_at' => today()->addDay()->toDateString()]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['quoted_at']);
    }

    public function test_comparing_a_product_ranks_suppliers_by_sar_price_per_basis_and_keeps_only_the_latest_per_supplier(): void
    {
        Sanctum::actingAs($this->officer);

        // Alpha: an old USD 800/MT (SAR 3,000) superseded by a new USD 780 (SAR 2,925).
        $this->quote($this->alpha, ['quoted_at' => today()->subDays(20)->toDateString()]);
        $this->quote($this->alpha, [], [['product_id' => $this->rice->id, 'price' => 780, 'price_basis' => 'PER_MT']]);
        // Beta quotes in AED, per MT: 2,900 AED x 1.02 = SAR 2,958 — dearer than Alpha's latest.
        $this->quote($this->beta, ['currency_id' => $this->aed->id], [['product_id' => $this->rice->id, 'price' => 2900, 'price_basis' => 'PER_MT']]);
        // A per-bag quote is kept apart: it can't be compared with per-MT.
        $this->quote($this->beta, [], [['product_id' => $this->rice->id, 'price' => 30, 'price_basis' => 'PER_BAG']]);

        $response = $this->getJson("/api/v1/supplier-quotes/compare?product_id={$this->rice->id}")->assertOk();

        $response->assertJsonCount(2, 'groups')
            ->assertJsonPath('groups.0.price_basis', 'PER_MT')
            ->assertJsonCount(2, 'groups.0.quotes')
            ->assertJsonPath('groups.0.quotes.0.supplier.name', 'Alpha Foods')
            ->assertJsonPath('groups.0.quotes.0.price_sar', 2925)
            ->assertJsonPath('groups.0.quotes.0.is_lowest', true)
            ->assertJsonPath('groups.0.quotes.1.supplier.name', 'Beta Trading')
            ->assertJsonPath('groups.0.quotes.1.price_sar', 2958)
            ->assertJsonPath('groups.0.quotes.1.above_lowest_pct', 1.1)
            ->assertJsonPath('groups.1.price_basis', 'PER_BAG');

        // With every quote, not just each supplier's latest, Alpha's old one shows too.
        $this->getJson("/api/v1/supplier-quotes/compare?product_id={$this->rice->id}&latest_only=0")
            ->assertJsonCount(3, 'groups.0.quotes');
    }

    public function test_a_cost_typed_in_sar_replaces_the_converted_price_in_the_comparison(): void
    {
        Sanctum::actingAs($this->officer);

        // Alpha converts to SAR 2,925, but its typed SAR cost of 3,100 is what is compared.
        $this->quote($this->alpha, [], [['product_id' => $this->rice->id, 'price' => 780, 'price_basis' => 'PER_MT', 'cost_sar' => 3100]]);
        // Beta has no typed cost, so its price converts: 2,900 AED x 1.02 = SAR 2,958.
        $this->quote($this->beta, ['currency_id' => $this->aed->id], [['product_id' => $this->rice->id, 'price' => 2900, 'price_basis' => 'PER_MT']]);

        $this->getJson("/api/v1/supplier-quotes/compare?product_id={$this->rice->id}")
            ->assertOk()
            ->assertJsonPath('groups.0.quotes.0.supplier.name', 'Beta Trading')
            ->assertJsonPath('groups.0.quotes.0.price_sar', 2958)
            ->assertJsonPath('groups.0.quotes.1.supplier.name', 'Alpha Foods')
            ->assertJsonPath('groups.0.quotes.1.price_sar', 3100);
    }

    public function test_an_expired_quote_can_be_left_out_of_the_comparison(): void
    {
        Sanctum::actingAs($this->officer);

        $this->quote($this->alpha, ['quoted_at' => today()->subDays(10)->toDateString(), 'valid_until' => today()->subDay()->toDateString()]);
        $this->quote($this->beta, ['valid_until' => today()->addDays(5)->toDateString()], [['product_id' => $this->rice->id, 'price' => 900, 'price_basis' => 'PER_MT']]);

        $this->getJson("/api/v1/supplier-quotes/compare?product_id={$this->rice->id}")->assertJsonCount(2, 'groups.0.quotes');
        $this->getJson("/api/v1/supplier-quotes/compare?product_id={$this->rice->id}&valid_only=1")
            ->assertJsonCount(1, 'groups.0.quotes')
            ->assertJsonPath('groups.0.quotes.0.supplier.name', 'Beta Trading');
    }

    public function test_the_best_price_report_gives_one_row_per_product_with_the_cheapest_current_offer(): void
    {
        Sanctum::actingAs($this->officer);

        $this->quote($this->alpha, [], [
            ['product_id' => $this->rice->id, 'price' => 800, 'price_basis' => 'PER_MT'],
            ['product_id' => $this->sugar->id, 'price' => 500, 'price_basis' => 'PER_MT'],
        ]);
        $this->quote($this->beta, [], [['product_id' => $this->rice->id, 'price' => 700, 'price_basis' => 'PER_MT']]);

        $response = $this->getJson('/api/v1/supplier-quotes/best')->assertOk();

        $response->assertJsonPath('summary.products', 2)
            ->assertJsonPath('summary.suppliers', 2)
            ->assertJsonPath('summary.quotes', 2)
            ->assertJsonCount(2, 'data');

        $rice = collect($response->json('data'))->firstWhere('product.name', 'Basmati Rice');
        $this->assertSame('Beta Trading', $rice['best']['supplier']['name']);
        $this->assertSame(2, $rice['suppliers_count']);
        // Alpha is USD 800 vs Beta USD 700: the dearest is 14.3% above the cheapest.
        $this->assertEquals(14.3, $rice['spread_pct']);

        // For one supplier: only their products, flagged when they are the cheapest.
        $alphaOnly = $this->getJson("/api/v1/supplier-quotes/best?supplier_id={$this->alpha->id}")->json('data');
        $this->assertCount(2, $alphaOnly);
        $this->assertFalse(collect($alphaOnly)->firstWhere('product.name', 'Basmati Rice')['best_is_filtered_supplier']);
        $this->assertTrue(collect($alphaOnly)->firstWhere('product.name', 'White Sugar')['best_is_filtered_supplier']);
    }

    public function test_the_list_can_be_filtered_by_product_supplier_channel_and_searched(): void
    {
        Sanctum::actingAs($this->officer);

        $this->quote($this->alpha, ['channel' => 'EMAIL']);
        $this->quote($this->beta, ['channel' => 'PHONE'], [['product_id' => $this->sugar->id, 'price' => 500, 'price_basis' => 'PER_MT']]);

        $this->getJson('/api/v1/supplier-quotes')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson("/api/v1/supplier-quotes?product_id={$this->sugar->id}")->assertJsonCount(1, 'data')->assertJsonPath('data.0.supplier.name', 'Beta Trading');
        $this->getJson("/api/v1/supplier-quotes?supplier_id={$this->alpha->id}")->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/supplier-quotes?channel=PHONE')->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/supplier-quotes?search=basmati')->assertJsonCount(1, 'data')->assertJsonPath('data.0.product.name', 'Basmati Rice');
        $this->getJson('/api/v1/supplier-quotes?search=beta')->assertJsonCount(1, 'data')->assertJsonPath('data.0.supplier.name', 'Beta Trading');
        $this->getJson('/api/v1/supplier-quotes?sort=price_asc')->assertJsonPath('data.0.price', 500);
    }

    public function test_a_quote_can_be_edited_and_its_items_replaced_then_deleted(): void
    {
        Sanctum::actingAs($this->officer);
        $id = $this->quote($this->alpha);

        $this->putJson("/api/v1/supplier-quotes/{$id}", $this->payload($this->alpha, ['channel' => 'EMAIL'], [
            ['product_id' => $this->sugar->id, 'price' => 510, 'price_basis' => 'PER_MT'],
        ]))->assertOk()->assertJsonPath('data.channel', 'EMAIL')->assertJsonPath('data.items.0.product.name', 'White Sugar');

        $this->assertDatabaseCount('supplier_quote_items', 1);

        $this->getJson("/api/v1/supplier-quotes/{$id}")->assertOk()->assertJsonPath('data.id', $id);

        $this->deleteJson("/api/v1/supplier-quotes/{$id}")->assertNoContent();
        $this->assertDatabaseCount('supplier_quotes', 0);
        $this->assertDatabaseCount('supplier_quote_items', 0);
    }

    public function test_quotes_from_another_branch_are_invisible_and_cannot_be_recorded_for_it(): void
    {
        $other = User::factory()->create(['branch_id' => $this->riyadh->id]);
        $other->givePermissionTo(['quotes.view', 'quotes.manage']);
        OrgScopeAssignment::create(['user_id' => $other->id, 'scope_type' => 'branch', 'scope_id' => $this->riyadh->id]);

        Sanctum::actingAs($other);
        $id = $this->quote($this->alpha, ['branch_id' => $this->riyadh->id]);

        Sanctum::actingAs($this->officer);
        $this->getJson('/api/v1/supplier-quotes')->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/supplier-quotes/{$id}")->assertNotFound();
        $this->deleteJson("/api/v1/supplier-quotes/{$id}")->assertNotFound();
        $this->postJson('/api/v1/supplier-quotes', $this->payload($this->alpha, ['branch_id' => $this->riyadh->id]))->assertForbidden();
    }

    public function test_viewing_needs_quotes_view_and_changing_needs_quotes_manage(): void
    {
        $viewer = User::factory()->create(['branch_id' => $this->jeddah->id]);
        $viewer->givePermissionTo('quotes.view');
        OrgScopeAssignment::create(['user_id' => $viewer->id, 'scope_type' => 'branch', 'scope_id' => $this->jeddah->id]);

        Sanctum::actingAs($viewer);
        $this->getJson('/api/v1/supplier-quotes')->assertOk();
        $this->postJson('/api/v1/supplier-quotes', $this->payload($this->alpha))->assertForbidden();

        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/v1/supplier-quotes')->assertForbidden();
        $this->getJson('/api/v1/supplier-quotes/best')->assertForbidden();
    }
}
