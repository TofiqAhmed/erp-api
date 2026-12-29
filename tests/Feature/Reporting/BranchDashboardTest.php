<?php

namespace Tests\Feature\Reporting;

use App\Models\User;
use App\Modules\Inventory\Models\SaleImport;
use App\Modules\Inventory\Models\StockReceipt;
use App\Modules\Inventory\Models\Warehouse;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Company;
use App\Modules\Organization\Models\Country;
use App\Modules\Organization\Models\Region;
use App\Modules\Procurement\Models\Product;
use App\Modules\Procurement\Models\ProductCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class BranchDashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_lists_the_branches_low_stock_most_urgent_first(): void
    {
        $region = Region::create(['code' => 'MEA', 'name' => 'Middle East']);
        $country = Country::create(['iso2' => 'SA', 'iso3' => 'SAU', 'name' => 'Saudi Arabia', 'region_id' => $region->id]);
        $company = Company::create(['region_id' => $region->id, 'country_id' => $country->id, 'name' => 'KSA Co']);
        $branch = Branch::create(['company_id' => $company->id, 'country_id' => $country->id, 'name' => 'Jeddah', 'code' => 'JED', 'type' => 'branch']);
        $warehouse = Warehouse::create(['company_id' => $company->id, 'branch_id' => $branch->id, 'name' => 'Jeddah Warehouse']);

        $manager = User::factory()->create(['branch_id' => $branch->id]);
        $manager->givePermissionTo(Permission::findOrCreate('inventory.view', 'web'));

        $category = ProductCategory::create(['code' => 'RICE', 'name' => 'Rice']);
        $products = [];

        foreach (['Selling low' => 4, 'Idle low' => 2, 'Out' => 0, 'Plenty' => 500] as $name => $qty) {
            $product = $products[$name] = Product::create(['category_id' => $category->id, 'sku' => $name, 'name' => $name]);
            $receipt = StockReceipt::create(['warehouse_id' => $warehouse->id, 'product_id' => $product->id, 'received_date' => '2026-11-01', 'received_by' => $manager->id, 'gross_qty' => $qty]);
            $receipt->batches()->create(['product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'batch_number' => $name, 'qty_received' => $qty, 'qty_remaining' => $qty, 'status' => 'AVAILABLE']);
        }

        $import = SaleImport::create(['branch_id' => $branch->id, 'warehouse_id' => $warehouse->id, 'sale_date' => '2026-11-26', 'imported_by' => $manager->id]);
        $import->sales()->create(['branch_id' => $branch->id, 'product_id' => $products['Selling low']->id, 'sale_date' => '2026-11-26', 'qty' => 2, 'value' => 100, 'gross_profit' => 10]);

        Sanctum::actingAs($manager);

        $this->getJson('/api/v1/dashboard/branch')
            ->assertOk()
            ->assertJsonPath('counts', ['products' => 4, 'low' => 2, 'out' => 1])
            ->assertJsonCount(3, 'low_stock')
            ->assertJsonPath('low_stock.0.name', 'Selling low')
            ->assertJsonPath('low_stock.0.days_left', 2)
            ->assertJsonPath('low_stock.1.name', 'Out')
            // Sales figures need their own permission.
            ->assertJsonPath('daily_sales', null)
            ->assertJsonPath('product_origins', ['import' => 0, 'local' => 4]);

        $this->getJson('/api/v1/dashboard/branch?threshold=1')->assertJsonCount(1, 'low_stock');
    }
}
