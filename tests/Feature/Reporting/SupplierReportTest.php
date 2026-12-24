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

class SupplierReportTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Branch $jeddah;

    private Branch $riyadh;

    private Currency $currency;

    private Product $product;

    private UnitOfMeasure $uom;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $region = Region::create(['code' => 'MEA', 'name' => 'Middle East']);
        $country = Country::create(['iso2' => 'SA', 'iso3' => 'SAU', 'name' => 'Saudi Arabia', 'region_id' => $region->id]);
        $this->company = Company::create(['region_id' => $region->id, 'country_id' => $country->id, 'name' => 'KSA Co']);
        $this->jeddah = Branch::create(['company_id' => $this->company->id, 'country_id' => $country->id, 'name' => 'Jeddah', 'code' => 'JED', 'type' => 'branch']);
        $this->riyadh = Branch::create(['company_id' => $this->company->id, 'country_id' => $country->id, 'name' => 'Riyadh', 'code' => 'RUH', 'type' => 'branch']);
        $this->currency = Currency::create(['code' => 'AED', 'name' => 'UAE Dirham', 'symbol' => 'AED']);
        $category = ProductCategory::create(['code' => 'RICE', 'name' => 'Rice']);
        $this->uom = UnitOfMeasure::create(['code' => 'KG', 'name' => 'Kilogram']);
        $this->product = Product::create(['category_id' => $category->id, 'sku' => 'RICE', 'name' => 'Rice', 'default_uom_id' => $this->uom->id]);

        $this->manager = User::factory()->create(['branch_id' => $this->jeddah->id]);
        $this->manager->givePermissionTo(Permission::findOrCreate('reports.suppliers', 'web'));
        OrgScopeAssignment::create(['user_id' => $this->manager->id, 'scope_type' => 'branch', 'scope_id' => $this->jeddah->id]);
    }

    /**
     * Approved order (1 AED = 2 SAR) with one shipment whose containers are
     * offloaded on the given day; null leaves the shipment pending.
     *
     * @param  array<string, mixed>  $order
     * @param  array<string, mixed>  $shipment
     */
    private function order(Supplier $supplier, float $amount, array $order = [], ?array $shipment = null, ?string $offloadedOn = null, ?Branch $branch = null): PurchaseOrder
    {
        $branch ??= $this->jeddah;

        $po = PurchaseOrder::create([
            'po_number' => 'PO-'.uniqid(),
            'company_id' => $this->company->id,
            'branch_id' => $branch->id,
            'supplier_id' => $supplier->id,
            'order_date' => today()->subDays(30),
            'currency_id' => $this->currency->id,
            'exchange_rate_to_sar' => 2,
            'pi_amount' => $amount,
            'total_sar_amount' => $amount * 2,
            'payment_type' => 'CREDIT',
            'status' => 'APPROVED',
            'created_by' => $this->manager->id,
            ...$order,
        ]);

        $line = $po->items()->create(['product_id' => $this->product->id, 'uom_id' => $this->uom->id, 'qty' => 10, 'price_per_unit' => 1, 'price_basis' => 'PER_MT', 'currency_id' => $this->currency->id, 'line_amount' => $amount]);

        if ($shipment !== null) {
            $ship = Shipment::create([
                'bl_number' => 'BL-'.uniqid(), 'supplier_id' => $supplier->id, 'company_id' => $this->company->id,
                'branch_id' => $branch->id, 'status' => $offloadedOn ? 'COMPLETE' : 'PENDING', 'created_by' => $this->manager->id, ...$shipment,
            ]);
            $ship->items()->create(['purchase_order_item_id' => $line->id, 'product_id' => $this->product->id, 'qty' => 10]);
            $ship->containers()->create(['container_number' => 'C-'.uniqid(), 'qty_declared' => 10, 'qty_offloaded' => $offloadedOn ? 10 : 0, 'unloaded_at' => $offloadedOn]);
        }

        return $po;
    }

    public function test_it_reports_purchases_payments_and_delivery_per_supplier(): void
    {
        $alpha = Supplier::create(['code' => 'ALP', 'name' => 'Alpha']);
        $beta = Supplier::create(['code' => 'BET', 'name' => 'Beta']);

        // Alpha: one delivered 2 days late (ETA 10 days ago, arrived 8 days ago)
        // and fully paid; one still awaiting shipment with half paid and overdue.
        $delivered = $this->order($alpha, 1000, ['status' => 'COMPLETED'], ['eta_date' => today()->subDays(10)], today()->subDays(8)->toDateTimeString());
        $delivered->payments()->create(['amount' => 1000, 'payment_date' => today(), 'reason_type' => 'BALANCE', 'reason' => 'Final', 'created_by' => $this->manager->id]);
        $open = $this->order($alpha, 400, [], ['eta_date' => today()->subDays(2), 'payment_due_date' => today()->subDays(1)]);
        $open->payments()->create(['amount' => 100, 'payment_date' => today(), 'reason_type' => 'ADVANCE', 'reason' => 'Advance', 'created_by' => $this->manager->id]);
        // Beta: delivered early (ETA in 2 days, arrived yesterday), unpaid, not yet due.
        $this->order($beta, 500, ['status' => 'COMPLETED'], ['eta_date' => today()->addDays(2), 'payment_due_date' => today()->addDays(20)], today()->subDay()->toDateTimeString());

        // Never shown: other branch, and unapproved orders.
        $this->order($alpha, 9999, [], null, null, $this->riyadh);
        $this->order($alpha, 7777, ['status' => 'DRAFT']);

        Sanctum::actingAs($this->manager);

        $response = $this->getJson('/api/v1/reports/suppliers')->assertOk();

        $response->assertJsonPath('summary.suppliers', 2)
            ->assertJsonPath('summary.orders', 3)
            ->assertJsonPath('summary.purchases_sar', 3800)
            // Alpha paid 1000 + 100 AED, i.e. SAR 2,200.
            ->assertJsonPath('summary.paid_sar', 2200)
            // Alpha owes 300 AED (SAR 600), Beta 500 AED (SAR 1,000).
            ->assertJsonPath('summary.outstanding_sar', 1600)
            ->assertJsonPath('summary.overdue_sar', 600)
            ->assertJsonPath('summary.with_overdue_shipment', 1)
            ->assertJsonPath('summary.with_late_delivery', 1)
            ->assertJsonPath('summary.completed_shipments', 2)
            ->assertJsonPath('summary.on_time_pct', 50);

        // Outstanding first: Beta (SAR 1,000) before Alpha (SAR 600).
        $this->assertSame('Beta', $response->json('suppliers.0.supplier.name'));

        $alphaRow = collect($response->json('suppliers'))->firstWhere('supplier.name', 'Alpha');
        $this->assertSame(2, $alphaRow['orders']['total']);
        $this->assertSame(1, $alphaRow['orders']['open']);
        $this->assertSame(1, $alphaRow['shipments']['overdue']);
        $this->assertSame(1, $alphaRow['delivery']['late']);
        $this->assertSame(2.0, (float) $alphaRow['delivery']['avg_delay_days']);
        $this->assertSame(22.0, (float) $alphaRow['delivery']['avg_lead_days']);
        $this->assertArrayNotHasKey('order_list', $alphaRow);

        // Its details add up to the row, and leave out the same orders.
        $details = $this->getJson('/api/v1/reports/suppliers/'.$alpha->id)->assertOk()
            ->assertJsonCount(2, 'orders')
            ->assertJsonCount(2, 'payments')
            ->assertJsonCount(2, 'shipments')
            ->assertJsonCount(2, 'containers');
        $this->assertEquals($alphaRow['purchases']['value_sar'], collect($details->json('orders'))->sum('value_sar'));
        $this->assertEquals($alphaRow['payments']['outstanding_sar'], collect($details->json('orders'))->sum('balance_sar'));
        $this->assertEquals($alphaRow['payments']['overdue_sar'], collect($details->json('orders'))->where('payment_overdue', true)->sum('balance_sar'));
        $this->assertEquals($alphaRow['payments']['paid_sar'], collect($details->json('payments'))->sum('amount_sar'));
        $arrived = collect($details->json('shipments'))->firstWhere('status', 'COMPLETE');
        $this->assertSame([2, 22, [$delivered->id]], [$arrived['delay_days'], $arrived['lead_days'], $arrived['order_ids']]);
        $this->assertSame(1, collect($details->json('shipments'))->where('is_overdue', true)->count());
    }

    public function test_filter_narrows_the_suppliers(): void
    {
        $alpha = Supplier::create(['code' => 'ALP', 'name' => 'Alpha']);
        $beta = Supplier::create(['code' => 'BET', 'name' => 'Beta']);
        $this->order($alpha, 400, [], ['eta_date' => today()->subDays(2), 'payment_due_date' => today()->subDays(1)]);
        $paid = $this->order($beta, 500, ['status' => 'COMPLETED']);
        $paid->payments()->create(['amount' => 500, 'payment_date' => today(), 'reason_type' => 'BALANCE', 'reason' => 'Final', 'created_by' => $this->manager->id]);

        Sanctum::actingAs($this->manager);

        $this->getJson('/api/v1/reports/suppliers?filter=outstanding')
            ->assertOk()
            ->assertJsonCount(1, 'suppliers')
            ->assertJsonPath('suppliers.0.supplier.name', 'Alpha')
            // The summary stays the whole picture.
            ->assertJsonPath('summary.suppliers', 2);

        $this->getJson('/api/v1/reports/suppliers?filter=overdue_shipment')
            ->assertOk()
            ->assertJsonCount(1, 'suppliers');
    }

    public function test_it_requires_the_reports_view_permission(): void
    {
        $user = User::factory()->create();
        OrgScopeAssignment::create(['user_id' => $user->id, 'scope_type' => 'global']);

        Sanctum::actingAs($user);

        $this->getJson('/api/v1/reports/suppliers')->assertForbidden();
        $this->getJson('/api/v1/reports/suppliers/1')->assertForbidden();
    }
}
