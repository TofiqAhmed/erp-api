<?php

namespace Tests\Feature\Reporting;

use App\Models\User;
use App\Modules\ImportExport\Models\Shipment;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Company;
use App\Modules\Organization\Models\Currency;
use App\Modules\Procurement\Models\Product;
use App\Modules\Procurement\Models\PurchaseOrder;
use App\Modules\Procurement\Models\PurchaseOrderItem;
use App\Modules\Procurement\Models\Supplier;
use App\Modules\Procurement\Models\UnitOfMeasure;
use App\Modules\TallySync\Models\TallyMaster;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsTallyBook;
use Tests\TestCase;

class OrderStockReportTest extends TestCase
{
    use BuildsTallyBook, RefreshDatabase;

    private const URL = '/api/v1/reports/orders/stock';

    private Supplier $supplier;

    private Currency $currency;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTallyBook();
        $this->supplier = Supplier::query()->create(['code' => 'SUP-1', 'name' => 'Alpha']);
        $this->currency = Currency::query()->create(['code' => 'SAR', 'name' => 'Saudi Riyal', 'symbol' => 'SAR']);
    }

    public function test_it_adds_what_open_orders_still_bring_to_the_stock_in_hand(): void
    {
        $this->order('PO-1', 'APPROVED', 40);
        $shipped = $this->order('PO-2', 'PARTIALLY_SHIPPED', 100);
        $shipment = $this->shipment($shipped, 60);
        foreach ([30, null] as $n => $offloaded) {
            $shipment->containers()->create(['container_number' => "C-$n", 'qty_declared' => 30, 'qty_offloaded' => $offloaded ?? 0])
                ->items()->create(['purchase_order_item_id' => $shipped->id, 'product_id' => $shipped->product_id, 'qty' => 30, 'qty_offloaded' => $offloaded]);
        }
        // None of these is on its way to this company's stock.
        foreach (['DRAFT', 'PENDING_APPROVAL', 'REJECTED', 'CANCELLED', 'COMPLETED'] as $status) {
            $this->order("PO-$status", $status, 1000);
        }
        $this->order('PO-UAE', 'APPROVED', 1000, $this->uae);

        $this->actingAsUserOf(null, 'reports.orders');
        $response = $this->getJson(self::URL)->assertOk()->assertJsonCount(2, 'products');

        // 40 not shipped, and 100 less the 30 offloaded.
        $rice = $response->json('products.0');
        $this->assertSame(self::RICE, $rice['name']);
        $this->assertEquals([100, 110, 210, 'Bag'], [$rice['on_hand'], $rice['coming'], $rice['total'], $rice['unit']]);
        $this->assertSame('2027-01-10', $rice['next_eta']);
        $this->assertSame(['PO-1', 'PO-2'], array_column($rice['orders'], 'po_number'));
        $this->assertEquals([100, 60, 30, 70], [$rice['orders'][1]['ordered'], $rice['orders'][1]['shipped'], $rice['orders'][1]['received'], $rice['orders'][1]['coming']]);

        $this->assertSame('LOCAL', $rice['origin']);
        Product::query()->where('name', self::RICE)->update(['part_no' => 'IMP-101003']);
        $this->getJson(self::URL)->assertJsonPath('products.0.origin', 'IMPORT')->assertJsonPath('products.1.origin', 'LOCAL');

        $sago = $response->json('products.1');
        $this->assertEquals([50, 0, 50, []], [$sago['on_hand'], $sago['coming'], $sago['total'], $sago['orders']]);
    }

    public function test_containers_without_contents_share_what_was_offloaded(): void
    {
        $item = $this->order('PO-1', 'PARTIALLY_SHIPPED', 100);
        $this->shipment($item, 80)->containers()->create(['container_number' => 'C-1', 'qty_declared' => 40, 'qty_offloaded' => 10]);

        $this->actingAsUserOf($this->ksa, 'reports.orders');

        // A quarter of the 80 shipped.
        $this->assertEquals(80, $this->getJson(self::URL)->assertOk()->json('products.0.coming'));
    }

    public function test_an_order_in_another_unit_is_not_added_up(): void
    {
        $kilo = UnitOfMeasure::query()->create(['code' => 'Kg', 'name' => 'Kilogram']);
        $this->order('PO-1', 'APPROVED', 40)->update(['uom_id' => $kilo->id]);

        $this->actingAsUserOf($this->ksa, 'reports.orders');
        $row = $this->getJson(self::URL)->assertOk()->json('products.0');

        $this->assertNull($row['coming']);
        $this->assertNull($row['total']);
        $this->assertCount(1, $row['orders']);
    }

    public function test_it_tells_the_containers_a_product_is_still_to_come_in(): void
    {
        // 5 containers: one offloaded, one on its way, 3 not booked.
        $item = $this->order('PO-1', 'PARTIALLY_SHIPPED', 100);
        $order = PurchaseOrder::query()->findOrFail($item->purchase_order_id);
        $order->update(['container_count' => 5]);
        $shipment = $this->shipment($item, 60);
        $ids = [];
        foreach ([30, null] as $n => $offloaded) {
            $container = $shipment->containers()->create(['container_number' => "C-$n", 'qty_declared' => 30, 'qty_offloaded' => $offloaded ?? 0]);
            $container->items()->create(['purchase_order_item_id' => $item->id, 'product_id' => $item->product_id, 'qty' => 30, 'qty_offloaded' => $offloaded]);
            $ids[] = $container->id;
        }
        // An order that never said how many.
        $this->order('PO-2', 'APPROVED', 10);

        $this->actingAsUserOf($this->ksa, 'reports.orders');
        $lines = $this->getJson(self::URL)->assertOk()->json('products.0.orders');
        $this->assertSame(['booked' => [$ids[1]], 'not_booked' => 3, 'shared' => false], $lines[0]['containers']);
        $this->assertSame(['booked' => [], 'not_booked' => null, 'shared' => false], $lines[1]['containers']);

        // Another product of the order, not shipped yet, comes in the same 3.
        $order->items()->create([...$item->only(['uom_id', 'qty', 'price_per_unit', 'price_basis', 'currency_id', 'line_amount']), 'product_id' => Product::query()->where('name', self::SAGO)->firstOrFail()->id]);
        $products = collect($this->getJson(self::URL)->assertOk()->json('products'))->keyBy('name');
        $this->assertSame(['booked' => [$ids[1]], 'not_booked' => 3, 'shared' => true], $products[self::RICE]['orders'][0]['containers']);
        $this->assertSame(['booked' => [], 'not_booked' => 3, 'shared' => true], $products[self::SAGO]['orders'][0]['containers']);
    }

    public function test_it_tells_the_tonnes_ordered(): void
    {
        $this->order('PO-1', 'APPROVED', 3125)->update(['order_qty' => 125]);
        $bags = $this->order('PO-2', 'APPROVED', 500);
        $bags->update(['price_basis' => 'PER_BAG', 'order_qty' => 500]);
        $bags->packings()->create(['pack_weight_value' => 40, 'pack_weight_unit' => 'KG']);
        // Neither tonnes nor a weight.
        $this->order('PO-3', 'APPROVED', 10)->update(['price_basis' => 'PER_BAG', 'order_qty' => 10]);

        $this->actingAsUserOf($this->ksa, 'reports.orders');
        $orders = $this->getJson(self::URL)->assertOk()->json('products.0.orders');
        $this->assertEquals([125, 20, null], array_column($orders, 'ordered_mt'));
    }

    public function test_values_need_the_inventory_permission(): void
    {
        $rice = TallyMaster::query()->where('name', self::RICE)->firstOrFail();
        $rice->update(['payload' => [...$rice->payload, 'openingvalue' => '-900.00']]);
        $this->order('PO-1', 'APPROVED', 40)->update(['direct_cost' => 12]);
        // No direct cost: 10 for 10 bags at 3.75.
        $this->order('PO-2', 'APPROVED', 10);
        PurchaseOrder::query()->where('po_number', 'PO-2')->update(['exchange_rate_to_sar' => 3.75, 'payment_type' => 'CREDIT']);

        $this->actingAsUserOf($this->ksa, 'reports.orders', 'reports.inventory');
        $row = $this->getJson(self::URL)->assertOk()->json('products.0');
        $this->assertEquals([900, 517.5, 1417.5], [$row['stock_value'], $row['coming_value'], $row['total_value']]);
        $this->assertEquals(['CASH' => 480, 'CREDIT' => 37.5], array_column($row['orders'], 'coming_value', 'payment_type'));

        $this->actingAsUserOf($this->ksa, 'reports.orders');
        $row = $this->getJson(self::URL)->assertOk()->json('products.0');
        $this->assertNull($row['stock_value'] ?? $row['coming_value'] ?? $row['total_value'] ?? $row['orders'][0]['coming_value']);
    }

    public function test_it_needs_the_permission_and_the_company(): void
    {
        $this->actingAsUserOf($this->ksa);
        $this->getJson(self::URL)->assertForbidden();

        $this->actingAsUserOf($this->uae, 'reports.orders');
        $this->getJson(self::URL)->assertOk()->assertJsonCount(0, 'products');
    }

    private function order(string $number, string $status, float $qty, ?Company $company = null): PurchaseOrderItem
    {
        $company ??= $this->ksa;
        $branch = Branch::query()->firstOrCreate(['company_id' => $company->id], ['country_id' => $company->country_id, 'name' => $company->name, 'code' => "B{$company->id}", 'type' => 'branch']);

        return PurchaseOrder::query()->create([
            'po_number' => $number, 'company_id' => $company->id, 'branch_id' => $branch->id, 'supplier_id' => $this->supplier->id,
            'order_date' => '2026-12-01', 'currency_id' => $this->currency->id, 'payment_type' => 'CASH', 'status' => $status,
            'created_by' => User::factory()->create()->id,
        ])->items()->create([
            'product_id' => Product::query()->where('name', self::RICE)->firstOrFail()->id,
            'uom_id' => UnitOfMeasure::query()->firstOrCreate(['code' => 'Bag'], ['name' => 'Bag'])->id,
            'qty' => $qty, 'price_per_unit' => 1, 'price_basis' => 'PER_MT', 'currency_id' => $this->currency->id, 'line_amount' => $qty,
        ]);
    }

    private function shipment(PurchaseOrderItem $item, float $qty): Shipment
    {
        $order = PurchaseOrder::query()->findOrFail($item->purchase_order_id);
        $shipment = Shipment::query()->create([
            'bl_number' => "BL-{$order->po_number}", 'supplier_id' => $order->supplier_id, 'company_id' => $order->company_id,
            'branch_id' => $order->branch_id, 'status' => 'PARTIALLY_UNLOADED', 'eta_date' => '2027-01-10', 'created_by' => $order->created_by,
        ]);
        $shipment->items()->create(['purchase_order_item_id' => $item->id, 'product_id' => $item->product_id, 'qty' => $qty]);

        return $shipment;
    }
}
