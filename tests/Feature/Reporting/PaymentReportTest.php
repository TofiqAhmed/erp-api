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

class PaymentReportTest extends TestCase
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
        $this->manager->givePermissionTo(Permission::findOrCreate('reports.payments', 'web'));
        OrgScopeAssignment::create(['user_id' => $this->manager->id, 'scope_type' => 'branch', 'scope_id' => $this->jeddah->id]);
    }

    /**
     * An approved order of $amount AED (rate 1 AED = 1 SAR to keep sums simple)
     * with one shipment carrying the given payment due date and B/L date.
     *
     * @param  array<string, mixed>  $shipment
     * @param  array<string, mixed>  $order
     */
    private function payableOrder(Supplier $supplier, float $amount, ?array $shipment, array $order = [], ?Branch $branch = null): PurchaseOrder
    {
        $branch ??= $this->jeddah;

        $po = PurchaseOrder::create([
            'po_number' => 'PO-'.uniqid(),
            'company_id' => $this->company->id,
            'branch_id' => $branch->id,
            'supplier_id' => $supplier->id,
            'order_date' => today(),
            'currency_id' => $this->currency->id,
            'exchange_rate_to_sar' => 1,
            'pi_amount' => $amount,
            'total_sar_amount' => $amount,
            'payment_type' => 'CREDIT',
            'status' => 'APPROVED',
            'created_by' => $this->manager->id,
            ...$order,
        ]);

        if ($shipment !== null) {
            $line = $po->items()->create(['product_id' => $this->product->id, 'uom_id' => $this->uom->id, 'qty' => 10, 'price_per_unit' => 1, 'price_basis' => 'PER_MT', 'currency_id' => $this->currency->id, 'line_amount' => $amount]);
            $ship = Shipment::create([
                'bl_number' => 'BL-'.uniqid(), 'supplier_id' => $supplier->id, 'company_id' => $this->company->id,
                'branch_id' => $branch->id, 'status' => 'PENDING', 'created_by' => $this->manager->id, ...$shipment,
            ]);
            $ship->items()->create(['purchase_order_item_id' => $line->id, 'product_id' => $this->product->id, 'qty' => 10]);
        }

        return $po;
    }

    public function test_it_groups_what_is_owed_by_urgency_and_supplier(): void
    {
        $alpha = Supplier::create(['code' => 'ALP', 'name' => 'Alpha']);
        $beta = Supplier::create(['code' => 'BET', 'name' => 'Beta']);

        // Alpha: 1000 overdue (a 400 advance already paid, so 600 left), 500 due in 3 days.
        $overdue = $this->payableOrder($alpha, 1000, ['payment_due_date' => today()->subDays(5)]);
        $overdue->payments()->create(['amount' => 400, 'payment_date' => today(), 'reason_type' => 'ADVANCE', 'reason' => 'Advance payment', 'created_by' => $this->manager->id]);
        $this->payableOrder($alpha, 500, ['payment_due_date' => today()->addDays(3)]);
        // Beta: 2000 due in a month; 300 with no schedule at all.
        $this->payableOrder($beta, 2000, ['payment_due_date' => today()->addDays(30)]);
        $this->payableOrder($beta, 300, null);

        // Fully paid orders, other branches' orders and unapproved drafts never show up.
        $paid = $this->payableOrder($alpha, 100, ['payment_due_date' => today()->subDays(1)]);
        $paid->payments()->create(['amount' => 100, 'payment_date' => today(), 'reason_type' => 'BALANCE', 'reason' => 'Final', 'created_by' => $this->manager->id]);
        $this->payableOrder($alpha, 9999, ['payment_due_date' => today()], [], $this->riyadh);
        $this->payableOrder($alpha, 7777, ['payment_due_date' => today()], ['status' => 'DRAFT']);

        Sanctum::actingAs($this->manager);

        $response = $this->getJson('/api/v1/reports/payments')->assertOk();

        $response->assertJsonPath('summary.payments_pending', 4)
            ->assertJsonPath('summary.outstanding_sar', 3400)
            ->assertJsonPath('summary.suppliers_to_pay', 2)
            ->assertJsonPath('summary.overdue.count', 1)
            ->assertJsonPath('summary.overdue.amount_sar', 600)
            ->assertJsonPath('summary.due_soon.count', 1)
            ->assertJsonPath('summary.due_soon.amount_sar', 500)
            ->assertJsonPath('summary.upcoming.count', 1)
            ->assertJsonPath('summary.no_due_date.count', 1)
            ->assertJsonPath('summary.urgent.count', 2)
            ->assertJsonPath('summary.urgent.amount_sar', 1100)
            ->assertJsonPath('summary.partly_paid', 1);

        // Most urgent first, and the most urgent supplier first.
        $this->assertSame('OVERDUE', $response->json('orders.0.urgency'));
        $this->assertSame(600, $response->json('orders.0.balance'));
        $this->assertCount(1, $response->json('orders.0.payments'));
        $response->assertJsonPath('orders.0.payments.0.amount', 400)
            ->assertJsonPath('orders.0.payments.0.date', today()->toDateString())
            ->assertJsonPath('orders.0.payments.0.reason', 'Advance payment');
        $this->assertSame('Alpha', $response->json('suppliers.0.supplier.name'));
        $this->assertSame(1100, $response->json('suppliers.0.urgent_sar'));
        $this->assertSame('UPCOMING', $response->json('suppliers.1.worst_urgency'));
    }

    public function test_due_date_falls_back_to_bl_date_plus_credit_days(): void
    {
        $alpha = Supplier::create(['code' => 'ALP', 'name' => 'Alpha']);
        $this->payableOrder($alpha, 500, ['bl_date' => today()->subDays(40)], ['payment_days' => 45]);

        Sanctum::actingAs($this->manager);

        $this->getJson('/api/v1/reports/payments')
            ->assertOk()
            ->assertJsonPath('orders.0.due_date', today()->addDays(5)->toDateString())
            ->assertJsonPath('orders.0.days_to_due', 5)
            ->assertJsonPath('orders.0.urgency', 'DUE_SOON');
    }

    public function test_urgency_filter_narrows_orders_and_suppliers(): void
    {
        $alpha = Supplier::create(['code' => 'ALP', 'name' => 'Alpha']);
        $beta = Supplier::create(['code' => 'BET', 'name' => 'Beta']);
        $this->payableOrder($alpha, 600, ['payment_due_date' => today()->subDays(5)]);
        $this->payableOrder($beta, 2000, ['payment_due_date' => today()->addDays(30)]);

        Sanctum::actingAs($this->manager);

        $this->getJson('/api/v1/reports/payments?urgency=URGENT')
            ->assertOk()
            ->assertJsonCount(1, 'orders')
            ->assertJsonCount(1, 'suppliers')
            ->assertJsonPath('suppliers.0.supplier.name', 'Alpha')
            // The summary stays the whole picture.
            ->assertJsonPath('summary.payments_pending', 2);
    }

    public function test_summary_only_skips_the_row_lists(): void
    {
        $alpha = Supplier::create(['code' => 'ALP', 'name' => 'Alpha']);
        $this->payableOrder($alpha, 600, ['payment_due_date' => today()->subDays(5)]);

        Sanctum::actingAs($this->manager);

        $this->getJson('/api/v1/reports/payments?summary_only=1')
            ->assertOk()
            ->assertJsonPath('summary.overdue.count', 1)
            ->assertJsonCount(0, 'orders')
            ->assertJsonCount(0, 'suppliers');
    }

    public function test_it_requires_the_reports_view_permission(): void
    {
        $user = User::factory()->create();
        OrgScopeAssignment::create(['user_id' => $user->id, 'scope_type' => 'global']);

        Sanctum::actingAs($user);

        $this->getJson('/api/v1/reports/payments')->assertForbidden();
    }
}
