<?php

namespace Tests\Feature\Reporting;

use App\Models\User;
use App\Modules\Access\Models\OrgScopeAssignment;
use App\Modules\Inventory\Models\Sale;
use App\Modules\Inventory\Models\SaleImport;
use App\Modules\Inventory\Models\Warehouse;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Company;
use App\Modules\Organization\Models\Country;
use App\Modules\Organization\Models\Region;
use App\Modules\Procurement\Models\Product;
use App\Modules\Procurement\Models\ProductCategory;
use App\Modules\Procurement\Models\UnitOfMeasure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class SalesReportTest extends TestCase
{
    use RefreshDatabase;

    private Branch $jeddah;

    private Branch $riyadh;

    private Warehouse $jeddahWarehouse;

    private User $manager;

    private ProductCategory $grains;

    private ProductCategory $rice;

    private UnitOfMeasure $uom;

    protected function setUp(): void
    {
        parent::setUp();

        $region = Region::create(['code' => 'MEA', 'name' => 'Middle East']);
        $country = Country::create(['iso2' => 'SA', 'iso3' => 'SAU', 'name' => 'Saudi Arabia', 'region_id' => $region->id]);
        $company = Company::create(['region_id' => $region->id, 'country_id' => $country->id, 'name' => 'KSA Co']);
        $this->jeddah = Branch::create(['company_id' => $company->id, 'country_id' => $country->id, 'name' => 'Jeddah', 'code' => 'JED', 'type' => 'branch']);
        $this->riyadh = Branch::create(['company_id' => $company->id, 'country_id' => $country->id, 'name' => 'Riyadh', 'code' => 'RUH', 'type' => 'branch']);
        $this->jeddahWarehouse = Warehouse::create(['company_id' => $company->id, 'branch_id' => $this->jeddah->id, 'name' => 'Jeddah WH']);
        $this->grains = ProductCategory::create(['code' => 'GRAINS', 'name' => 'Grains']);
        // A sub-category rolls up into its main category in the report.
        $this->rice = ProductCategory::create(['code' => 'RICE', 'name' => 'Rice', 'parent_id' => $this->grains->id]);
        $this->uom = UnitOfMeasure::create(['code' => 'KG', 'name' => 'Kilogram']);

        $this->manager = User::factory()->create(['branch_id' => $this->jeddah->id]);
        $this->manager->givePermissionTo(Permission::findOrCreate('reports.sales', 'web'));
        $this->manager->givePermissionTo(Permission::findOrCreate('inventory.view', 'web'));
        OrgScopeAssignment::create(['user_id' => $this->manager->id, 'scope_type' => 'branch', 'scope_id' => $this->jeddah->id]);
    }

    private function product(string $name): Product
    {
        return Product::create(['category_id' => $this->rice->id, 'sku' => $name, 'name' => $name, 'default_uom_id' => $this->uom->id]);
    }

    /**
     * Record one product's sale on a day, as Tally's daily upload would.
     */
    private function sale(Product $product, string $date, float $qty, float $value, float $cost, ?Branch $branch = null): void
    {
        $branch ??= $this->jeddah;

        $import = SaleImport::firstOrCreate(
            ['branch_id' => $branch->id, 'sale_date' => $date],
            ['warehouse_id' => $this->jeddahWarehouse->id, 'imported_by' => $this->manager->id]
        );

        Sale::create([
            'sale_import_id' => $import->id, 'branch_id' => $branch->id, 'product_id' => $product->id,
            'sale_date' => $date, 'qty' => $qty, 'value' => $value, 'consumption' => $cost, 'gross_profit' => $value - $cost,
        ]);
    }

    public function test_it_reports_sales_cost_and_profit_with_a_comparison_to_the_previous_period(): void
    {
        $rice = $this->product('Rice');
        $sugar = $this->product('Sugar');

        // Previous period (the 2 days before): SAR 1,000 of sales.
        $this->sale($rice, '2026-11-20', 10, 1000, 800);
        // Current period (2 days, ending at the latest upload).
        $this->sale($rice, '2026-11-23', 10, 1200, 900);
        $this->sale($sugar, '2026-11-23', 5, 300, 350);   // sold below cost
        $this->sale($sugar, '2026-11-24', 5, 500, 300);
        $this->sale($rice, '2026-11-24', -2, -240, -180); // a return
        // Another branch's sales are never shown.
        $this->sale($rice, '2026-11-24', 999, 99999, 1, $this->riyadh);

        Sanctum::actingAs($this->manager);

        $response = $this->getJson('/api/v1/reports/sales?days=2')->assertOk();

        $response->assertJsonPath('period.from', '2026-11-23')
            ->assertJsonPath('period.to', '2026-11-24')
            ->assertJsonPath('period.previous_from', '2026-11-21')
            ->assertJsonPath('summary.sales_value', 1760)
            ->assertJsonPath('summary.cost', 1370)
            ->assertJsonPath('summary.gross_profit', 390)
            ->assertJsonPath('summary.uploaded_days', 2)
            ->assertJsonPath('summary.avg_daily_sales', 880)
            ->assertJsonPath('summary.returns_value', -240)
            ->assertJsonPath('summary.best_day.date', '2026-11-23')
            ->assertJsonPath('summary.previous.sales_value', 0)
            ->assertJsonCount(2, 'daily')
            ->assertJsonCount(1, 'branches')
            ->assertJsonPath('branches.0.share_pct', 100);

        // Both products roll up into the main "Grains" category.
        $response->assertJsonPath('categories.0.category.name', 'Grains')
            ->assertJsonPath('categories.0.products', 2);

        // Best seller first; Sugar sold 800 for 650 cost so it still profits overall.
        $this->assertSame('Rice', $response->json('products.0.product.name'));
        $this->assertSame(960, $response->json('products.0.value'));
        $this->assertSame(-240, $response->json('products.0.returns_value'));
    }

    public function test_it_compares_with_the_period_before(): void
    {
        $rice = $this->product('Rice');
        $this->sale($rice, '2026-11-23', 10, 1000, 800);
        $this->sale($rice, '2026-11-24', 10, 1500, 900);

        Sanctum::actingAs($this->manager);

        // Latest day vs the one before it: +50%.
        $this->getJson('/api/v1/reports/sales?days=1')
            ->assertOk()
            ->assertJsonPath('summary.sales_value', 1500)
            ->assertJsonPath('summary.previous.sales_value', 1000)
            ->assertJsonPath('summary.sales_change_pct', 50)
            ->assertJsonPath('summary.gross_profit_change_pct', 200);
    }

    public function test_filters_pick_out_loss_making_and_returned_products(): void
    {
        $good = $this->product('Good');
        $loss = $this->product('Loss');
        $returned = $this->product('Returned');
        $this->sale($good, '2026-11-24', 10, 1000, 600);
        $this->sale($loss, '2026-11-24', 10, 500, 700);
        $this->sale($returned, '2026-11-24', 10, 400, 300);
        $this->sale($returned, '2026-11-24', -1, -40, -30);

        Sanctum::actingAs($this->manager);

        $this->getJson('/api/v1/reports/sales?filter=loss_making')
            ->assertOk()
            ->assertJsonCount(1, 'products')
            ->assertJsonPath('products.0.product.name', 'Loss')
            ->assertJsonPath('summary.loss_making_products', 1)
            ->assertJsonPath('summary.loss_amount', -200);

        $this->getJson('/api/v1/reports/sales?filter=returns')
            ->assertOk()
            ->assertJsonCount(1, 'products')
            ->assertJsonPath('products.0.product.name', 'Returned');
    }

    public function test_it_handles_having_no_sales_at_all(): void
    {
        Sanctum::actingAs($this->manager);

        $this->getJson('/api/v1/reports/sales')
            ->assertOk()
            ->assertJsonPath('period', null)
            ->assertJsonPath('summary.sales_value', 0)
            ->assertJsonCount(0, 'products');
    }

    public function test_it_requires_report_and_inventory_permissions(): void
    {
        $user = User::factory()->create();
        OrgScopeAssignment::create(['user_id' => $user->id, 'scope_type' => 'global']);
        $user->givePermissionTo(Permission::findOrCreate('reports.sales', 'web'));

        Sanctum::actingAs($user);

        $this->getJson('/api/v1/reports/sales')->assertForbidden();
    }
}
