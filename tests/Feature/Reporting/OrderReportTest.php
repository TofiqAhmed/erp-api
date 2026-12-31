<?php

namespace Tests\Feature\Reporting;

use App\Models\User;
use App\Modules\Access\Models\OrgScopeAssignment;
use App\Modules\ImportExport\Models\Shipment;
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
use Tests\TestCase;

class OrderReportTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Branch $jeddah;

    private Supplier $supplier;

    private Currency $currency;

    private Product $product;

    private UnitOfMeasure $uom;

    protected function setUp(): void
    {
        parent::setUp();

        $region = Region::create(['code' => 'MEA', 'name' => 'Middle East']);
        $country = Country::create(['iso2' => 'SA', 'iso3' => 'SAU', 'name' => 'Saudi Arabia', 'region_id' => $region->id]);
        $this->company = Company::create(['region_id' => $region->id, 'country_id' => $country->id, 'name' => 'KSA Co']);
        $this->jeddah = Branch::create(['company_id' => $this->company->id, 'country_id' => $country->id, 'name' => 'Jeddah', 'code' => 'JED', 'type' => 'branch']);
        $this->currency = Currency::create(['code' => 'SAR', 'name' => 'Saudi Riyal', 'symbol' => 'SAR']);
        $this->supplier = Supplier::create(['code' => 'SUP-1', 'name' => 'Test Supplier']);
        $category = ProductCategory::create(['code' => 'RICE', 'name' => 'Rice']);
        $this->uom = $uom = UnitOfMeasure::create(['code' => 'KG', 'name' => 'Kilogram']);
        $this->product = Product::create(['category_id' => $category->id, 'sku' => 'RICE-1', 'name' => 'Rice', 'default_uom_id' => $uom->id]);
    }

    private function globalUser(bool $withPermission = true): User
    {
        $user = User::factory()->create();
        OrgScopeAssignment::create(['user_id' => $user->id, 'scope_type' => 'global']);

        if ($withPermission) {
            $user->givePermissionTo(Permission::findOrCreate('reports.orders', 'web'));
        }

        return $user;
    }

    /**
     * Order with one line of 1000 and one shipment carrying 600 of it,
     * split over containers: 1 fully offloaded, 1 partly, 1 untouched.
     */
    private function orderWithShipment(string $status, int $containerCount, array $offloaded, string $poNumber = 'PO-1'): PurchaseOrder
    {
        $order = PurchaseOrder::create([
            'po_number' => $poNumber,
            'company_id' => $this->company->id,
            'branch_id' => $this->jeddah->id,
            'supplier_id' => $this->supplier->id,
            'order_date' => now(),
            'currency_id' => $this->currency->id,
            'payment_type' => 'CASH',
            'status' => $status,
            'container_count' => $containerCount,
            'created_by' => User::factory()->create()->id,
        ]);

        $line = $order->items()->create([
            'product_id' => $this->product->id,
            'uom_id' => $this->uom->id,
            'qty' => 1000,
            'price_per_unit' => 1, 'price_basis' => 'PER_MT',
            'currency_id' => $this->currency->id,
            'line_amount' => 1000,
        ]);

        $shipment = Shipment::create([
            'bl_number' => "BL-{$poNumber}",
            'supplier_id' => $this->supplier->id,
            'company_id' => $this->company->id,
            'branch_id' => $this->jeddah->id,
            'status' => 'PARTIALLY_UNLOADED',
            'eta_date' => now()->subDays(3),
            'created_by' => User::factory()->create()->id,
        ]);

        $shipment->items()->create(['purchase_order_item_id' => $line->id, 'product_id' => $this->product->id, 'qty' => 600]);

        foreach ($offloaded as $index => $qty) {
            $shipment->containers()->create(['container_number' => "{$poNumber}-C{$index}", 'qty_declared' => 100, 'qty_offloaded' => $qty]);
        }

        return $order;
    }

    public function test_it_reports_order_container_and_shipment_progress(): void
    {
        // Ordered 5 containers; 3 booked: complete, partial, pending.
        $this->orderWithShipment('PARTIALLY_SHIPPED', 5, [100, 40, 0]);

        Sanctum::actingAs($this->globalUser());

        $response = $this->getJson('/api/v1/reports/orders')->assertOk();

        $response->assertJsonPath('summary.orders.partially_shipped', 1)
            ->assertJsonPath('summary.containers.ordered', 5)
            ->assertJsonPath('summary.containers.booked', 3)
            ->assertJsonPath('summary.containers.not_yet_booked', 2)
            ->assertJsonPath('summary.containers.complete', 1)
            ->assertJsonPath('summary.containers.partial', 1)
            ->assertJsonPath('summary.containers.pending', 1)
            ->assertJsonPath('summary.shipments.overdue', 1)
            ->assertJsonPath('orders.0.qty.ordered', 1000)
            ->assertJsonPath('orders.0.qty.shipped', 600)
            ->assertJsonPath('orders.0.qty.balance', 400)
            ->assertJsonPath('orders.0.containers.not_yet_booked', 2);

        $this->assertCount(3, $response->json('containers'));
        $response->assertJsonPath('orders.0.items', [['id' => $response->json('orders.0.items.0.id'), 'product' => 'Rice', 'origin' => 'LOCAL', 'unit' => 'KG', 'ordered' => 1000, 'shipped' => 600, 'balance' => 400]])
            ->assertJsonCount(1, 'shipments')
            ->assertJsonPath('shipments.0.bl_number', 'BL-PO-1')
            ->assertJsonPath('shipments.0.is_overdue', true)
            ->assertJsonPath('shipments.0.orders.0.po_number', 'PO-1')
            ->assertJsonPath('containers.0.orders.0.id', $response->json('orders.0.id'))
            ->assertJsonPath('shipments.0.containers', 3)
            ->assertJsonPath('shipments.0.offloaded', 1);
    }

    public function test_container_status_filter_limits_orders_and_containers(): void
    {
        $this->orderWithShipment('PARTIALLY_SHIPPED', 3, [100, 40, 0], 'PO-A');
        $this->orderWithShipment('SHIPPED', 1, [0], 'PO-B');

        Sanctum::actingAs($this->globalUser());

        $response = $this->getJson('/api/v1/reports/orders?container_status=PARTIAL')->assertOk();

        $this->assertCount(1, $response->json('orders'));
        $this->assertCount(1, $response->json('containers'));
        $this->assertSame('PO-A', $response->json('orders.0.po_number'));
    }

    public function test_status_filter_and_shared_shipments_are_not_double_counted(): void
    {
        $first = $this->orderWithShipment('SHIPPED', 2, [0, 0], 'PO-A');
        $second = PurchaseOrder::create([
            'po_number' => 'PO-B',
            'company_id' => $this->company->id,
            'branch_id' => $this->jeddah->id,
            'supplier_id' => $this->supplier->id,
            'order_date' => now(),
            'currency_id' => $this->currency->id,
            'payment_type' => 'CASH',
            'status' => 'SHIPPED',
            'container_count' => 2,
            'created_by' => User::factory()->create()->id,
        ]);
        $line = $second->items()->create(['product_id' => $this->product->id, 'uom_id' => $this->uom->id, 'qty' => 50, 'price_per_unit' => 1, 'price_basis' => 'PER_MT', 'currency_id' => $this->currency->id, 'line_amount' => 50]);
        Shipment::where('bl_number', 'BL-PO-A')->first()->items()->create(['purchase_order_item_id' => $line->id, 'product_id' => $this->product->id, 'qty' => 50]);

        Sanctum::actingAs($this->globalUser());

        $this->getJson('/api/v1/reports/orders?status[]=SHIPPED')
            ->assertOk()
            ->assertJsonPath('summary.orders.shipped', 2)
            ->assertJsonPath('summary.containers.booked', 2)
            ->assertJsonCount(2, 'containers');

        $this->assertNotNull($first);
    }

    public function test_summary_only_skips_the_row_lists(): void
    {
        $this->orderWithShipment('SHIPPED', 1, [0]);

        Sanctum::actingAs($this->globalUser());

        $this->getJson('/api/v1/reports/orders?summary_only=1')
            ->assertOk()
            ->assertJsonPath('summary.orders.shipped', 1)
            ->assertJsonCount(0, 'orders')
            ->assertJsonCount(0, 'containers');
    }

    public function test_it_requires_the_reports_view_permission(): void
    {
        Sanctum::actingAs($this->globalUser(withPermission: false));

        $this->getJson('/api/v1/reports/orders')->assertForbidden();
    }
}
