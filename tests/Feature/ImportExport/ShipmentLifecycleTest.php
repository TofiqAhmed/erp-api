<?php

namespace Tests\Feature\ImportExport;

use App\Models\User;
use App\Modules\Access\Models\OrgScopeAssignment;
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

class ShipmentLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private Branch $jeddah;

    private Branch $riyadh;

    private Supplier $supplier;

    private Product $product;

    private User $logisticsOfficer;

    protected function setUp(): void
    {
        parent::setUp();

        $region = Region::create(['code' => 'MEA', 'name' => 'Middle East']);
        $country = Country::create(['iso2' => 'SA', 'iso3' => 'SAU', 'name' => 'Saudi Arabia', 'region_id' => $region->id]);
        $company = Company::create(['region_id' => $region->id, 'country_id' => $country->id, 'name' => 'KSA Co']);
        $this->jeddah = Branch::create(['company_id' => $company->id, 'country_id' => $country->id, 'name' => 'Jeddah', 'code' => 'JED', 'type' => 'branch']);
        $this->riyadh = Branch::create(['company_id' => $company->id, 'country_id' => $country->id, 'name' => 'Riyadh', 'code' => 'RUH', 'type' => 'hq']);

        $this->supplier = Supplier::create(['code' => 'SUP-TEST', 'name' => 'Narpa Narin']);
        $category = ProductCategory::create(['code' => 'RICE', 'name' => 'Rice']);
        $uom = UnitOfMeasure::create(['code' => 'KG', 'name' => 'Kilogram']);
        $this->product = Product::create(['category_id' => $category->id, 'sku' => 'RICE-TEST', 'name' => 'Test Rice', 'default_uom_id' => $uom->id]);

        $role = Role::findOrCreate('Warehouse/Logistics Officer', 'web');
        $role->givePermissionTo(Permission::findOrCreate('shipments.manage', 'web'));
        $role->givePermissionTo(Permission::findOrCreate('shipments.view', 'web'));

        $this->logisticsOfficer = User::factory()->create(['branch_id' => $this->jeddah->id]);
        $this->logisticsOfficer->assignRole($role);
        OrgScopeAssignment::create(['user_id' => $this->logisticsOfficer->id, 'scope_type' => 'branch', 'scope_id' => $this->jeddah->id]);
    }

    private function shipmentPayload(?int $branchId = null): array
    {
        return [
            'bl_number' => 'CULVMER2600643',
            'supplier_id' => $this->supplier->id,
            'branch_id' => $branchId ?? $this->jeddah->id,
            'fasah_number' => 'F-20260905-515',
            'containers' => [
                ['container_number' => 'CONT-001', 'qty_declared' => 1250],
                ['container_number' => 'CONT-002', 'qty_declared' => 1250],
                ['container_number' => 'CONT-003', 'qty_declared' => 1250],
                ['container_number' => 'CONT-004', 'qty_declared' => 1250],
            ],
            'items' => [
                ['product_id' => $this->product->id, 'qty' => 5000, 'packing_description' => '20KG'],
            ],
        ];
    }

    public function test_logistics_officer_can_create_a_shipment_with_containers_pending_by_default(): void
    {
        Sanctum::actingAs($this->logisticsOfficer);

        $response = $this->postJson('/api/v1/shipments', $this->shipmentPayload());

        $response->assertCreated()
            ->assertJsonPath('data.status', 'PENDING')
            ->assertJsonCount(4, 'data.containers');

        $this->assertDatabaseCount('containers', 4);
    }

    public function test_offloading_some_containers_marks_shipment_partially_unloaded(): void
    {
        Sanctum::actingAs($this->logisticsOfficer);
        $response = $this->postJson('/api/v1/shipments', $this->shipmentPayload());
        $shipmentId = $response->json('data.id');
        $firstContainerId = $response->json('data.containers.0.id');

        $offloadResponse = $this->postJson("/api/v1/shipments/{$shipmentId}/containers/{$firstContainerId}/offload");

        $offloadResponse->assertOk()->assertJsonPath('data.status', 'PARTIALLY_UNLOADED');
        $this->assertSame('COMPLETE', $offloadResponse->json('data.containers.0.status'));
        $this->assertEquals(0, $offloadResponse->json('data.containers.0.balance'));
    }

    public function test_offloading_all_containers_marks_shipment_complete(): void
    {
        Sanctum::actingAs($this->logisticsOfficer);
        $response = $this->postJson('/api/v1/shipments', $this->shipmentPayload());
        $shipmentId = $response->json('data.id');
        $containerIds = collect($response->json('data.containers'))->pluck('id');

        foreach ($containerIds as $containerId) {
            $this->postJson("/api/v1/shipments/{$shipmentId}/containers/{$containerId}/offload")->assertOk();
        }

        $final = $this->getJson("/api/v1/shipments/{$shipmentId}");
        $final->assertOk()->assertJsonPath('data.status', 'COMPLETE');
    }

    public function test_branch_scoped_user_cannot_create_shipment_for_another_branch(): void
    {
        Sanctum::actingAs($this->logisticsOfficer);

        $response = $this->postJson('/api/v1/shipments', $this->shipmentPayload($this->riyadh->id));

        $response->assertUnprocessable()->assertJsonValidationErrors('branch_id');
    }

    public function test_branch_scoped_user_cannot_view_another_branchs_shipment(): void
    {
        $riyadhUser = User::factory()->create(['branch_id' => $this->riyadh->id]);
        $riyadhUser->assignRole('Warehouse/Logistics Officer');
        OrgScopeAssignment::create(['user_id' => $riyadhUser->id, 'scope_type' => 'branch', 'scope_id' => $this->riyadh->id]);

        Sanctum::actingAs($riyadhUser);
        $response = $this->postJson('/api/v1/shipments', $this->shipmentPayload($this->riyadh->id));
        $shipmentId = $response->json('data.id');

        Sanctum::actingAs($this->logisticsOfficer);
        $this->getJson("/api/v1/shipments/{$shipmentId}")->assertNotFound();
    }
}
