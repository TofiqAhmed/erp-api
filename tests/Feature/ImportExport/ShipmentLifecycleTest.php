<?php

namespace Tests\Feature\ImportExport;

use App\Models\User;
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
                ['container_number' => 'CONT-001', 'items' => [['product_id' => $this->product->id, 'qty' => 1250]]],
                ['container_number' => 'CONT-002', 'items' => [['product_id' => $this->product->id, 'qty' => 1250]]],
                ['container_number' => 'CONT-003', 'items' => [['product_id' => $this->product->id, 'qty' => 1250]]],
                ['container_number' => 'CONT-004', 'items' => [['product_id' => $this->product->id, 'qty' => 1250]]],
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

    public function test_a_container_can_hold_several_products_and_declares_their_total(): void
    {
        Sanctum::actingAs($this->logisticsOfficer);

        $other = Product::create(['category_id' => $this->product->category_id, 'sku' => 'RICE-2', 'name' => 'Other Rice', 'default_uom_id' => $this->product->default_uom_id]);

        $payload = $this->shipmentPayload();
        $payload['items'] = [
            ['product_id' => $this->product->id, 'qty' => 1000],
            ['product_id' => $other->id, 'qty' => 400],
        ];
        $payload['containers'] = [
            ['container_number' => 'CONT-001', 'items' => [
                ['product_id' => $this->product->id, 'qty' => 600],
                ['product_id' => $other->id, 'qty' => 400],
            ]],
            ['container_number' => 'CONT-002', 'items' => [['product_id' => $this->product->id, 'qty' => 400]]],
        ];

        $this->postJson('/api/v1/shipments', $payload)
            ->assertCreated()
            ->assertJsonPath('data.containers.0.qty_declared', '1000.000')
            ->assertJsonPath('data.containers.0.items.1.product_name', 'Other Rice')
            ->assertJsonPath('data.containers.1.qty_declared', '400.000');

        $this->assertDatabaseCount('container_items', 3);
    }

    public function test_offload_records_what_was_received_of_each_product(): void
    {
        Sanctum::actingAs($this->logisticsOfficer);

        $other = Product::create(['category_id' => $this->product->category_id, 'sku' => 'RICE-2', 'name' => 'Other Rice', 'default_uom_id' => $this->product->default_uom_id]);
        $payload = $this->shipmentPayload();
        $payload['items'] = [['product_id' => $this->product->id, 'qty' => 600], ['product_id' => $other->id, 'qty' => 400]];
        $payload['containers'] = [['container_number' => 'CONT-001', 'items' => $payload['items']]];

        $shipment = $this->postJson('/api/v1/shipments', $payload)->json('data');
        $container = $shipment['containers'][0];
        $url = "/api/v1/shipments/{$shipment['id']}/containers/{$container['id']}/offload";

        $this->postJson($url, ['qty_offloaded' => 900])->assertUnprocessable()->assertJsonValidationErrors('items');
        $this->postJson($url, ['items' => [['id' => $container['items'][0]['id'], 'qty_offloaded' => 600]]])
            ->assertUnprocessable()->assertJsonValidationErrors('items');

        $this->postJson($url, ['items' => [
            ['id' => $container['items'][0]['id'], 'qty_offloaded' => 590],
            ['id' => $container['items'][1]['id'], 'qty_offloaded' => 400],
        ]])
            ->assertOk()
            ->assertJsonPath('data.containers.0.qty_offloaded', '990.000')
            ->assertJsonPath('data.containers.0.items.0.qty_offloaded', '590.000')
            ->assertJsonPath('data.containers.0.status', 'PARTIAL');
    }

    public function test_containers_can_hold_more_or_less_than_the_item_qty(): void
    {
        Sanctum::actingAs($this->logisticsOfficer);

        foreach (['1300.000' => 1300, '1200.000' => 1200] as $declared => $qty) {
            $payload = $this->shipmentPayload();
            $payload['bl_number'] = "BL-{$qty}";
            $payload['containers'][0]['items'][0]['qty'] = $qty;

            $id = $this->postJson('/api/v1/shipments', $payload)
                ->assertCreated()
                ->assertJsonPath('data.containers.0.qty_declared', $declared)
                ->assertJsonPath('data.items.0.qty', '5000.000')
                ->json('data.id');
            $this->putJson("/api/v1/shipments/{$id}", $payload)->assertOk();
        }
    }

    public function test_containers_hold_nothing_that_is_not_on_the_shipment(): void
    {
        Sanctum::actingAs($this->logisticsOfficer);
        $payload = $this->shipmentPayload();
        $payload['containers'][0]['items'][] = ['product_id' => Product::create(['category_id' => $this->product->category_id, 'sku' => 'OTHER', 'name' => 'Other', 'default_uom_id' => $this->product->default_uom_id])->id, 'qty' => 5];

        $this->postJson('/api/v1/shipments', $payload)->assertUnprocessable()->assertJsonValidationErrors('containers');
    }

    public function test_changing_an_offload_needs_its_own_permission(): void
    {
        Sanctum::actingAs($this->logisticsOfficer);
        $payload = $this->shipmentPayload();
        $payload['containers'] = [$payload['containers'][0]];
        $shipment = $this->postJson('/api/v1/shipments', $payload)->json('data');
        $url = "/api/v1/shipments/{$shipment['id']}/containers/{$shipment['containers'][0]['id']}/offload";

        $this->postJson($url)->assertOk()->assertJsonPath('data.status', 'COMPLETE');
        $this->postJson($url, ['qty_offloaded' => 1200])->assertForbidden();

        // Also once the whole shipment is complete, and without shipments.manage.
        $editor = User::factory()->create(['branch_id' => $this->jeddah->id]);
        $editor->givePermissionTo(Permission::findOrCreate('shipments.edit-offload', 'web'));
        OrgScopeAssignment::create(['user_id' => $editor->id, 'scope_type' => 'branch', 'scope_id' => $this->jeddah->id]);
        Sanctum::actingAs($editor);
        $this->postJson($url, ['qty_offloaded' => 1200])->assertOk()
            ->assertJsonPath('data.status', 'PARTIALLY_UNLOADED')
            ->assertJsonPath('data.containers.0.qty_offloaded', '1200.000');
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

    public function test_a_shipment_stays_within_ones_own_branches(): void
    {
        $other = Branch::create([...$this->jeddah->only(['company_id', 'country_id', 'type']), 'name' => 'Elsewhere', 'code' => 'ELS']);
        $currency = Currency::firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'symbol' => '$']);
        $order = PurchaseOrder::create([
            'po_number' => 'PO-ELS', 'company_id' => $other->company_id, 'branch_id' => $other->id, 'supplier_id' => $this->supplier->id,
            'order_date' => '2026-09-01', 'currency_id' => $currency->id, 'exchange_rate_to_sar' => 3.75, 'pi_amount' => 1000,
            'total_sar_amount' => 3750, 'payment_type' => 'CREDIT', 'status' => 'APPROVED', 'created_by' => $this->logisticsOfficer->id,
        ]);
        $line = $order->items()->create(['product_id' => $this->product->id, 'qty' => 5000, 'uom_id' => $this->product->default_uom_id, 'price_per_unit' => 1, 'price_basis' => 'PER_BAG', 'currency_id' => $currency->id, 'line_amount' => 5000]);

        Sanctum::actingAs($this->logisticsOfficer);
        $id = $this->postJson('/api/v1/shipments', $this->shipmentPayload())->assertCreated()->json('data.id');
        $this->putJson("/api/v1/shipments/{$id}", ['branch_id' => $other->id])->assertJsonValidationErrors('branch_id');

        $payload = $this->shipmentPayload();
        $payload['items'][0]['purchase_order_item_id'] = $line->id;
        $this->postJson('/api/v1/shipments', $payload)->assertJsonValidationErrors('items');
        $this->putJson("/api/v1/shipments/{$id}", ['items' => $payload['items'], 'containers' => $payload['containers']])->assertJsonValidationErrors('items');
    }
}
