<?php

namespace Tests\Feature\Inventory;

use App\Models\User;
use App\Modules\Access\Models\OrgScopeAssignment;
use App\Modules\ImportExport\Models\Shipment;
use App\Modules\Inventory\Models\Warehouse;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Company;
use App\Modules\Organization\Models\Country;
use App\Modules\Organization\Models\Region;
use App\Modules\Procurement\Models\Product;
use App\Modules\Procurement\Models\ProductCategory;
use App\Modules\Procurement\Models\Supplier;
use App\Modules\Procurement\Models\UnitOfMeasure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ReceiveStockTest extends TestCase
{
    use RefreshDatabase;

    private Branch $jeddah;

    private Warehouse $warehouse;

    private User $logisticsOfficer;

    private Shipment $shipment;

    private int $shipmentItemId;

    protected function setUp(): void
    {
        parent::setUp();

        $region = Region::create(['code' => 'MEA', 'name' => 'Middle East']);
        $country = Country::create(['iso2' => 'SA', 'iso3' => 'SAU', 'name' => 'Saudi Arabia', 'region_id' => $region->id]);
        $company = Company::create(['region_id' => $region->id, 'country_id' => $country->id, 'name' => 'KSA Co']);
        $this->jeddah = Branch::create(['company_id' => $company->id, 'country_id' => $country->id, 'name' => 'Jeddah', 'code' => 'JED', 'type' => 'branch']);
        $this->warehouse = Warehouse::create(['company_id' => $company->id, 'branch_id' => $this->jeddah->id, 'name' => 'Jeddah Warehouse']);

        $supplier = Supplier::create(['code' => 'SUP-TEST', 'name' => 'Narpa Narin']);
        $category = ProductCategory::create(['code' => 'RICE', 'name' => 'Rice']);
        $uom = UnitOfMeasure::create(['code' => 'KG', 'name' => 'Kilogram']);
        $product = Product::create(['category_id' => $category->id, 'sku' => 'RICE-TEST', 'name' => 'Test Rice', 'default_uom_id' => $uom->id]);

        $role = Role::findOrCreate('Warehouse/Logistics Officer', 'web');
        $role->givePermissionTo(Permission::findOrCreate('inventory.receive', 'web'));
        $role->givePermissionTo(Permission::findOrCreate('inventory.view', 'web'));
        $role->givePermissionTo(Permission::findOrCreate('shipments.manage', 'web'));
        $role->givePermissionTo(Permission::findOrCreate('shipments.view', 'web'));

        $this->logisticsOfficer = User::factory()->create(['branch_id' => $this->jeddah->id]);
        $this->logisticsOfficer->assignRole($role);
        OrgScopeAssignment::create(['user_id' => $this->logisticsOfficer->id, 'scope_type' => 'branch', 'scope_id' => $this->jeddah->id]);

        $this->shipment = Shipment::create([
            'bl_number' => 'CULVMER2600643',
            'supplier_id' => $supplier->id,
            'company_id' => $company->id,
            'branch_id' => $this->jeddah->id,
            'status' => 'PENDING',
            'created_by' => $this->logisticsOfficer->id,
        ]);

        $container = $this->shipment->containers()->create(['container_number' => 'CONT-001', 'qty_declared' => 5000]);
        $this->shipmentItemId = $this->shipment->items()->create(['product_id' => $product->id, 'qty' => 5000])->id;

        // Fully offload so the shipment is COMPLETE and eligible for receiving.
        $container->update(['qty_offloaded' => 5000, 'unloaded_at' => now(), 'unloaded_by' => $this->logisticsOfficer->id]);
        $this->shipment->refreshStatus();
    }

    public function test_can_receive_stock_from_a_completed_shipment(): void
    {
        Sanctum::actingAs($this->logisticsOfficer);

        $response = $this->postJson("/api/v1/shipments/{$this->shipment->id}/receive", [
            'warehouse_id' => $this->warehouse->id,
            'receipts' => [
                [
                    'shipment_item_id' => $this->shipmentItemId,
                    'batch_number' => 'BATCH-001',
                    'expiry_date' => now()->addDays(10)->toDateString(),
                ],
            ],
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.0.batch_number', 'BATCH-001')
            ->assertJsonPath('data.0.qty_remaining', '5000.000')
            ->assertJsonPath('data.0.is_near_expiry', true);

        $this->assertDatabaseCount('stock_batches', 1);
        $this->assertDatabaseCount('stock_ledger_entries', 1);
        $this->assertDatabaseHas('stock_ledger_entries', ['type' => 'RECEIPT', 'qty_delta' => 5000]);
    }

    public function test_cannot_receive_stock_from_a_shipment_that_is_not_yet_complete(): void
    {
        $this->shipment->containers()->first()->update(['qty_offloaded' => 0]);
        $this->shipment->refreshStatus();

        Sanctum::actingAs($this->logisticsOfficer);

        $this->postJson("/api/v1/shipments/{$this->shipment->id}/receive", [
            'warehouse_id' => $this->warehouse->id,
            'receipts' => [['shipment_item_id' => $this->shipmentItemId, 'batch_number' => 'BATCH-001']],
        ])->assertForbidden();
    }

    public function test_near_expiry_filter_only_returns_batches_expiring_within_30_days(): void
    {
        Sanctum::actingAs($this->logisticsOfficer);

        $this->postJson("/api/v1/shipments/{$this->shipment->id}/receive", [
            'warehouse_id' => $this->warehouse->id,
            'receipts' => [
                ['shipment_item_id' => $this->shipmentItemId, 'batch_number' => 'NEAR', 'expiry_date' => now()->addDays(5)->toDateString()],
            ],
        ])->assertCreated();

        $response = $this->getJson('/api/v1/stock-batches?near_expiry=1');

        $response->assertOk()->assertJsonCount(1, 'data');
    }
}
