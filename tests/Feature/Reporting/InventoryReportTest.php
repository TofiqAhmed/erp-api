<?php

namespace Tests\Feature\Reporting;

use App\Models\User;
use App\Modules\Access\Models\OrgScopeAssignment;
use App\Modules\Inventory\Models\SaleImport;
use App\Modules\Inventory\Models\StockReceipt;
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

class InventoryReportTest extends TestCase
{
    use RefreshDatabase;

    private Branch $jeddah;

    private Branch $riyadh;

    private Warehouse $jeddahWarehouse;

    private Warehouse $riyadhWarehouse;

    private User $manager;

    private ProductCategory $category;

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
        $this->riyadhWarehouse = Warehouse::create(['company_id' => $company->id, 'branch_id' => $this->riyadh->id, 'name' => 'Riyadh WH']);
        $this->category = ProductCategory::create(['code' => 'RICE', 'name' => 'Rice']);
        $this->uom = UnitOfMeasure::create(['code' => 'KG', 'name' => 'Kilogram']);

        $this->manager = User::factory()->create(['branch_id' => $this->jeddah->id]);
        $this->manager->givePermissionTo(Permission::findOrCreate('reports.inventory', 'web'));
        $this->manager->givePermissionTo(Permission::findOrCreate('inventory.view', 'web'));
        OrgScopeAssignment::create(['user_id' => $this->manager->id, 'scope_type' => 'branch', 'scope_id' => $this->jeddah->id]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $batches
     */
    private function stock(Warehouse $warehouse, string $name, array $batches): Product
    {
        $product = Product::create(['category_id' => $this->category->id, 'sku' => $name, 'name' => $name, 'default_uom_id' => $this->uom->id]);

        foreach ($batches as $index => $batch) {
            $receipt = StockReceipt::create([
                'warehouse_id' => $warehouse->id, 'product_id' => $product->id, 'received_date' => today(),
                'received_by' => $this->manager->id, 'gross_qty' => 100, 'uom_id' => $this->uom->id,
            ]);
            $receipt->batches()->create([
                'product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'batch_number' => "{$name}-{$index}",
                'qty_received' => 100, 'status' => 'AVAILABLE', 'unit_cost_sar' => 2, ...$batch,
            ]);
        }

        return $product;
    }

    public function test_it_reports_stock_health_for_the_managers_branch_only(): void
    {
        $this->stock($this->jeddahWarehouse, 'Plenty', [['qty_remaining' => 500]]);
        $this->stock($this->jeddahWarehouse, 'Low', [['qty_remaining' => 4]]);
        $this->stock($this->jeddahWarehouse, 'Out', [['qty_remaining' => 0]]);
        $this->stock($this->jeddahWarehouse, 'Negative', [['qty_remaining' => -20]]);
        // Held-back stock never counts as on hand, so this product is out.
        $this->stock($this->jeddahWarehouse, 'Held', [['qty_remaining' => 40, 'status' => 'QUARANTINE']]);
        // Another branch's stock must never show up.
        $this->stock($this->riyadhWarehouse, 'Other branch', [['qty_remaining' => 1]]);

        Sanctum::actingAs($this->manager);

        $response = $this->getJson('/api/v1/reports/inventory')->assertOk();

        $response->assertJsonPath('summary.products.total', 5)
            ->assertJsonPath('summary.products.ok', 1)
            ->assertJsonPath('summary.products.low', 1)
            ->assertJsonPath('summary.products.out', 2)
            ->assertJsonPath('summary.products.negative', 1)
            ->assertJsonPath('summary.warehouses', 1)
            // Only the 500 "Plenty" units count, at SAR 2 each.
            ->assertJsonPath('summary.stock_value_sar', 1008);

        $this->assertNotContains('Other branch', collect($response->json('products'))->pluck('product.name')->all());
    }

    public function test_status_filter_narrows_the_lists(): void
    {
        $this->stock($this->jeddahWarehouse, 'Plenty', [['qty_remaining' => 500]]);
        $this->stock($this->jeddahWarehouse, 'Low', [['qty_remaining' => 4]]);

        Sanctum::actingAs($this->manager);

        $this->getJson('/api/v1/reports/inventory?status=LOW')
            ->assertOk()
            ->assertJsonCount(1, 'products')
            ->assertJsonCount(1, 'batches')
            ->assertJsonPath('products.0.product.name', 'Low');

        $this->getJson('/api/v1/reports/inventory?status=OUT')
            ->assertOk()
            ->assertJsonCount(0, 'products');
    }

    public function test_origin_filter_splits_import_and_local_stock(): void
    {
        $import = $this->stock($this->jeddahWarehouse, 'Imported rice', [['qty_remaining' => 500]]);
        $import->update(['part_no' => 'IMP-100']);
        $this->stock($this->jeddahWarehouse, 'Local rice', [['qty_remaining' => 500]]);

        Sanctum::actingAs($this->manager);

        $this->getJson('/api/v1/reports/inventory?origin=IMPORT')
            ->assertOk()
            ->assertJsonCount(1, 'products')
            ->assertJsonCount(1, 'batches')
            ->assertJsonPath('products.0.product.name', 'Imported rice');

        $this->getJson('/api/v1/reports/inventory?origin=LOCAL')
            ->assertOk()
            ->assertJsonCount(1, 'products')
            ->assertJsonPath('products.0.product.name', 'Local rice');

        $this->getJson('/api/v1/reports/inventory')->assertJsonCount(2, 'products');
    }

    public function test_stock_without_a_recorded_cost_is_valued_from_the_sales_cost(): void
    {
        $product = $this->stock($this->jeddahWarehouse, 'Rice', [['qty_remaining' => 100, 'unit_cost_sar' => null]]);

        $import = SaleImport::create(['branch_id' => $this->jeddah->id, 'warehouse_id' => $this->jeddahWarehouse->id, 'sale_date' => today(), 'imported_by' => $this->manager->id]);
        // Sold 20 units that cost SAR 60 in total, so SAR 3 each.
        $import->sales()->create(['branch_id' => $this->jeddah->id, 'product_id' => $product->id, 'sale_date' => today(), 'qty' => 20, 'value' => 100, 'consumption' => 60, 'gross_profit' => 40]);

        Sanctum::actingAs($this->manager);

        $this->getJson('/api/v1/reports/inventory')
            ->assertOk()
            ->assertJsonPath('summary.stock_value_sar', 300)
            ->assertJsonPath('summary.products_without_cost', 0)
            ->assertJsonPath('products.0.unit_cost_sar', 3)
            ->assertJsonPath('batches.0.value_sar', 300);
    }

    public function test_stock_with_no_cost_anywhere_is_flagged_instead_of_valued_at_zero_silently(): void
    {
        $this->stock($this->jeddahWarehouse, 'Rice', [['qty_remaining' => 100, 'unit_cost_sar' => null]]);

        Sanctum::actingAs($this->manager);

        $this->getJson('/api/v1/reports/inventory')
            ->assertOk()
            ->assertJsonPath('summary.stock_value_sar', 0)
            ->assertJsonPath('summary.products_without_cost', 1)
            ->assertJsonPath('batches.0.value_sar', null);
    }

    public function test_stock_value_follows_tallys_own_closing_value_including_negative_stock(): void
    {
        // Tally rate 2.5 on 10 units is 25, though the batch cost says SAR 2.
        $this->stock($this->jeddahWarehouse, 'Counted', [['qty_remaining' => 10, 'tally_qty' => 10, 'tally_rate' => 2.5, 'tally_value' => 25]]);
        // Negative in Tally, so it lowers the total like it does on the Inventory page.
        $this->stock($this->jeddahWarehouse, 'Overdrawn', [['qty_remaining' => -4, 'tally_qty' => -4, 'tally_rate' => 10, 'tally_value' => -40]]);
        // Tally's figure of 3 units valued 30, then 2 more arrived at the same rate.
        $this->stock($this->jeddahWarehouse, 'Topped up', [['qty_remaining' => 5, 'tally_qty' => 3, 'tally_rate' => 10, 'tally_value' => 30]]);

        Sanctum::actingAs($this->manager);

        $this->getJson('/api/v1/reports/inventory')
            ->assertOk()
            ->assertJsonPath('summary.stock_value_sar', 35);
    }

    public function test_no_cost_filter_lists_only_the_products_flagged_without_a_cost(): void
    {
        $this->stock($this->jeddahWarehouse, 'Costed', [['qty_remaining' => 100]]);
        $this->stock($this->jeddahWarehouse, 'Uncosted', [['qty_remaining' => 100, 'unit_cost_sar' => null]]);

        Sanctum::actingAs($this->manager);

        $this->getJson('/api/v1/reports/inventory?no_cost=1')
            ->assertOk()
            ->assertJsonPath('summary.products_without_cost', 1)
            ->assertJsonCount(1, 'products')
            ->assertJsonCount(1, 'batches')
            ->assertJsonPath('products.0.product.name', 'Uncosted');
    }

    public function test_summary_only_skips_the_row_lists(): void
    {
        $this->stock($this->jeddahWarehouse, 'Plenty', [['qty_remaining' => 500]]);

        Sanctum::actingAs($this->manager);

        $this->getJson('/api/v1/reports/inventory?summary_only=1')
            ->assertOk()
            ->assertJsonPath('summary.products.ok', 1)
            ->assertJsonCount(0, 'products')
            ->assertJsonCount(0, 'batches');
    }

    public function test_it_requires_report_and_inventory_permissions(): void
    {
        $user = User::factory()->create();
        OrgScopeAssignment::create(['user_id' => $user->id, 'scope_type' => 'global']);
        $user->givePermissionTo(Permission::findOrCreate('reports.inventory', 'web'));

        Sanctum::actingAs($user);

        $this->getJson('/api/v1/reports/inventory')->assertForbidden();
    }
}
