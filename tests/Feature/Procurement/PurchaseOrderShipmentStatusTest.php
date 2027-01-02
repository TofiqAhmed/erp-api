<?php

namespace Tests\Feature\Procurement;

use App\Models\User;
use App\Modules\Access\Models\ApprovalWorkflow;
use App\Modules\Access\Models\OrgScopeAssignment;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Company;
use App\Modules\Organization\Models\Country;
use App\Modules\Organization\Models\Currency;
use App\Modules\Organization\Models\Region;
use App\Modules\Procurement\Models\Product;
use App\Modules\Procurement\Models\ProductCategory;
use App\Modules\Procurement\Models\PurchaseOrder;
use App\Modules\Procurement\Models\Supplier;
use App\Modules\Procurement\Models\UnitOfMeasure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PurchaseOrderShipmentStatusTest extends TestCase
{
    use RefreshDatabase;

    private Branch $jeddah;

    private Supplier $supplier;

    private Product $product;

    private UnitOfMeasure $uom;

    private Currency $aed;

    private User $officer;

    private User $manager;

    private User $logisticsOfficer;

    protected function setUp(): void
    {
        parent::setUp();

        $region = Region::create(['code' => 'MEA', 'name' => 'Middle East']);
        $country = Country::create(['iso2' => 'SA', 'iso3' => 'SAU', 'name' => 'Saudi Arabia', 'region_id' => $region->id]);
        $company = Company::create(['region_id' => $region->id, 'country_id' => $country->id, 'name' => 'KSA Co']);
        $this->jeddah = Branch::create(['company_id' => $company->id, 'country_id' => $country->id, 'name' => 'Jeddah', 'code' => 'JED', 'type' => 'branch']);

        $this->aed = Currency::create(['code' => 'AED', 'name' => 'UAE Dirham', 'symbol' => 'AED']);
        $this->uom = UnitOfMeasure::create(['code' => 'BAG', 'name' => 'Bag']);
        $category = ProductCategory::create(['code' => 'LENTILS', 'name' => 'Lentils']);
        $this->product = Product::create(['category_id' => $category->id, 'sku' => 'LENT-TEST', 'name' => 'Test Dal', 'default_uom_id' => $this->uom->id]);
        $this->supplier = Supplier::create(['code' => 'SUP-TEST', 'name' => 'Test Supplier']);

        $workflow = ApprovalWorkflow::create(['module' => 'purchase_orders', 'name' => 'Standard Approval', 'is_active' => true]);
        $workflow->steps()->create(['step_order' => 1, 'is_final' => true]);

        $officerRole = Role::findOrCreate('Procurement Officer', 'web');
        $officerRole->givePermissionTo(Permission::findOrCreate('purchase-orders.create', 'web'));
        $officerRole->givePermissionTo(Permission::findOrCreate('purchase-orders.view', 'web'));

        $managerRole = Role::findOrCreate('Branch Manager', 'web');
        $managerRole->givePermissionTo(Permission::findOrCreate('purchase-orders.edit-approved', 'web'));
        $managerRole->givePermissionTo(Permission::findOrCreate('purchase-orders.approve', 'web'));
        $managerRole->givePermissionTo(Permission::findOrCreate('purchase-orders.view', 'web'));

        $logisticsRole = Role::findOrCreate('Warehouse/Logistics Officer', 'web');
        $logisticsRole->givePermissionTo(Permission::findOrCreate('shipments.manage', 'web'));
        $logisticsRole->givePermissionTo(Permission::findOrCreate('shipments.view', 'web'));

        $this->officer = User::factory()->create(['branch_id' => $this->jeddah->id]);
        $this->officer->assignRole($officerRole);
        OrgScopeAssignment::create(['user_id' => $this->officer->id, 'scope_type' => 'branch', 'scope_id' => $this->jeddah->id]);

        $this->manager = User::factory()->create(['branch_id' => $this->jeddah->id]);
        $this->manager->assignRole($managerRole);
        OrgScopeAssignment::create(['user_id' => $this->manager->id, 'scope_type' => 'branch', 'scope_id' => $this->jeddah->id]);

        $this->logisticsOfficer = User::factory()->create(['branch_id' => $this->jeddah->id]);
        $this->logisticsOfficer->assignRole($logisticsRole);
        OrgScopeAssignment::create(['user_id' => $this->logisticsOfficer->id, 'scope_type' => 'branch', 'scope_id' => $this->jeddah->id]);
    }

    private function approvedPurchaseOrderItemId(): array
    {
        Sanctum::actingAs($this->officer);
        $po = $this->postJson('/api/v1/purchase-orders', [
            'branch_id' => $this->jeddah->id,
            'supplier_id' => $this->supplier->id,
            'order_date' => '2026-11-19',
            'currency_id' => $this->aed->id,
            'exchange_rate_to_sar' => 1.02,
            'payment_type' => 'CREDIT',
            'items' => [
                [
                    'product_id' => $this->product->id,
                    'qty' => 1000,
                    'uom_id' => $this->uom->id,
                    'price_per_unit' => 44,
                    'price_basis' => 'PER_BAG',
                ],
            ],
        ])->json('data');

        $this->postJson("/api/v1/purchase-orders/{$po['id']}/submit");

        Sanctum::actingAs($this->manager);
        $this->postJson("/api/v1/purchase-orders/{$po['id']}/approve")->assertOk();

        return [$po['id'], $po['items'][0]['id']];
    }

    public function test_booking_a_shipment_against_an_approved_order_marks_it_shipped(): void
    {
        [$poId, $poItemId] = $this->approvedPurchaseOrderItemId();

        Sanctum::actingAs($this->logisticsOfficer);
        $this->postJson('/api/v1/shipments', [
            'bl_number' => 'CULVMER2600643',
            'supplier_id' => $this->supplier->id,
            'branch_id' => $this->jeddah->id,
            'containers' => [
                ['container_number' => 'CONT-001', 'items' => [['product_id' => $this->product->id, 'purchase_order_item_id' => $poItemId, 'qty' => 1000]]],
            ],
            'items' => [
                ['product_id' => $this->product->id, 'purchase_order_item_id' => $poItemId, 'qty' => 1000],
            ],
        ])->assertCreated();

        Sanctum::actingAs($this->manager);
        $this->getJson("/api/v1/purchase-orders/{$poId}")
            ->assertOk()
            ->assertJsonPath('data.status', 'SHIPPED');
    }

    public function test_partially_offloading_the_shipment_marks_the_order_partially_shipped(): void
    {
        [$poId, $poItemId] = $this->approvedPurchaseOrderItemId();

        Sanctum::actingAs($this->logisticsOfficer);
        $shipment = $this->postJson('/api/v1/shipments', [
            'bl_number' => 'CULVMER2600643',
            'supplier_id' => $this->supplier->id,
            'branch_id' => $this->jeddah->id,
            'containers' => [
                ['container_number' => 'CONT-001', 'items' => [['product_id' => $this->product->id, 'purchase_order_item_id' => $poItemId, 'qty' => 1000]]],
            ],
            'items' => [
                ['product_id' => $this->product->id, 'purchase_order_item_id' => $poItemId, 'qty' => 1000],
            ],
        ])->json('data');

        $this->postJson("/api/v1/shipments/{$shipment['id']}/containers/{$shipment['containers'][0]['id']}/offload", [
            'qty_offloaded' => 400,
        ])
            ->assertOk()
            ->assertJsonPath('data.status', 'PARTIALLY_UNLOADED');

        Sanctum::actingAs($this->manager);
        $this->getJson('/api/v1/purchase-orders')
            ->assertOk()
            ->assertJsonPath('data.0.container_quantities.declared', 1000)
            ->assertJsonPath('data.0.container_quantities.received', 400)
            ->assertJsonPath('data.0.container_quantities.complete', true);

        $this->getJson("/api/v1/purchase-orders/{$poId}")
            ->assertOk()
            ->assertJsonPath('data.status', 'PARTIALLY_SHIPPED');
    }

    public function test_fully_offloading_the_shipment_marks_the_order_completed(): void
    {
        [$poId, $poItemId] = $this->approvedPurchaseOrderItemId();

        Sanctum::actingAs($this->logisticsOfficer);
        $shipment = $this->postJson('/api/v1/shipments', [
            'bl_number' => 'CULVMER2600643',
            'supplier_id' => $this->supplier->id,
            'branch_id' => $this->jeddah->id,
            'containers' => [
                ['container_number' => 'CONT-001', 'items' => [['product_id' => $this->product->id, 'purchase_order_item_id' => $poItemId, 'qty' => 1000]]],
            ],
            'items' => [
                ['product_id' => $this->product->id, 'purchase_order_item_id' => $poItemId, 'qty' => 1000],
            ],
        ])->json('data');

        $this->postJson("/api/v1/shipments/{$shipment['id']}/containers/{$shipment['containers'][0]['id']}/offload")
            ->assertOk()
            ->assertJsonPath('data.status', 'COMPLETE');

        Sanctum::actingAs($this->manager);
        $this->getJson("/api/v1/purchase-orders/{$poId}")
            ->assertOk()
            ->assertJsonPath('data.status', 'COMPLETED')
            ->assertJsonPath('data.shipments.0.bl_number', 'CULVMER2600643');
    }

    public function test_branch_manager_can_edit_a_shipped_order_without_breaking_shipment_links(): void
    {
        [$poId, $poItemId] = $this->approvedPurchaseOrderItemId();

        Sanctum::actingAs($this->logisticsOfficer);
        $this->postJson('/api/v1/shipments', [
            'bl_number' => 'CULVMER2600643',
            'supplier_id' => $this->supplier->id,
            'branch_id' => $this->jeddah->id,
            'containers' => [
                ['container_number' => 'CONT-001', 'items' => [['product_id' => $this->product->id, 'purchase_order_item_id' => $poItemId, 'qty' => 600]]],
            ],
            'items' => [
                ['product_id' => $this->product->id, 'purchase_order_item_id' => $poItemId, 'qty' => 600],
            ],
        ])->assertCreated();

        $line = ['id' => $poItemId, 'product_id' => $this->product->id, 'qty' => 1200, 'uom_id' => $this->uom->id, 'price_per_unit' => 50, 'price_basis' => 'PER_BAG'];

        Sanctum::actingAs($this->officer);
        $this->putJson("/api/v1/purchase-orders/{$poId}", ['items' => [$line]])->assertForbidden();

        Sanctum::actingAs($this->manager);
        $this->putJson("/api/v1/purchase-orders/{$poId}", ['items' => [[...$line, 'qty' => 500]]])
            ->assertJsonValidationErrors('items');
        $this->putJson("/api/v1/purchase-orders/{$poId}", ['items' => [collect($line)->except('id')->all()]])
            ->assertJsonValidationErrors('items');
        $this->putJson("/api/v1/purchase-orders/{$poId}", ['items' => [$line]])
            ->assertOk()
            ->assertJsonPath('data.status', 'SHIPPED')
            ->assertJsonPath('data.items.0.id', $poItemId);

        $this->assertDatabaseHas('shipment_items', ['purchase_order_item_id' => $poItemId]);
        $this->assertDatabaseHas('container_items', ['purchase_order_item_id' => $poItemId]);

        PurchaseOrder::query()->whereKey($poId)->update(['status' => 'COMPLETED']);
        $this->putJson("/api/v1/purchase-orders/{$poId}", ['items' => [$line]])->assertForbidden();
    }
}
