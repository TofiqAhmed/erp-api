<?php

namespace Tests\Feature\Inventory;

use App\Models\User;
use App\Modules\Access\Models\OrgScopeAssignment;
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
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class StockBatchNearExpiryTest extends TestCase
{
    use RefreshDatabase;

    private Branch $jeddah;

    private Product $product;

    private User $logisticsOfficer;

    protected function setUp(): void
    {
        parent::setUp();

        $region = Region::create(['code' => 'MEA', 'name' => 'Middle East']);
        $country = Country::create(['iso2' => 'SA', 'iso3' => 'SAU', 'name' => 'Saudi Arabia', 'region_id' => $region->id]);
        $company = Company::create(['region_id' => $region->id, 'country_id' => $country->id, 'name' => 'KSA Co']);
        $this->jeddah = Branch::create(['company_id' => $company->id, 'country_id' => $country->id, 'name' => 'Jeddah', 'code' => 'JED', 'type' => 'branch']);

        $category = ProductCategory::create(['code' => 'RICE', 'name' => 'Rice']);
        $this->product = Product::create(['category_id' => $category->id, 'sku' => 'RICE-TEST', 'name' => 'Test Rice']);

        $role = Role::findOrCreate('Warehouse/Logistics Officer', 'web');

        foreach (['inventory.receive', 'inventory.view'] as $permission) {
            $role->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        $this->logisticsOfficer = User::factory()->create(['branch_id' => $this->jeddah->id]);
        $this->logisticsOfficer->assignRole($role);
        OrgScopeAssignment::create(['user_id' => $this->logisticsOfficer->id, 'scope_type' => 'branch', 'scope_id' => $this->jeddah->id]);

    }

    public function test_near_expiry_filter_only_returns_batches_expiring_within_30_days(): void
    {
        $warehouse = Warehouse::create(['company_id' => $this->jeddah->company_id, 'branch_id' => $this->jeddah->id, 'name' => 'Jeddah Warehouse']);
        $receipt = StockReceipt::create([
            'warehouse_id' => $warehouse->id,
            'product_id' => $this->product->id,
            'received_date' => now()->toDateString(),
            'received_by' => $this->logisticsOfficer->id,
            'gross_qty' => 10,
        ]);

        foreach (['NEAR' => 5, 'FAR' => 90] as $batchNumber => $days) {
            $receipt->batches()->create([
                'product_id' => $this->product->id,
                'warehouse_id' => $warehouse->id,
                'batch_number' => $batchNumber,
                'qty_received' => 5,
                'qty_remaining' => 5,
                'expiry_date' => now()->addDays($days)->toDateString(),
                'status' => 'AVAILABLE',
            ]);
        }

        Sanctum::actingAs($this->logisticsOfficer);

        $this->getJson('/api/v1/stock-batches?near_expiry=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.batch_number', 'NEAR');
    }
}
