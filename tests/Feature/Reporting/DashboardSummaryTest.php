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
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DashboardSummaryTest extends TestCase
{
    use RefreshDatabase;

    private Branch $jeddah;

    private Branch $riyadh;

    protected function setUp(): void
    {
        parent::setUp();

        $region = Region::create(['code' => 'MEA', 'name' => 'Middle East']);
        $country = Country::create(['iso2' => 'SA', 'iso3' => 'SAU', 'name' => 'Saudi Arabia', 'region_id' => $region->id]);
        $company = Company::create(['region_id' => $region->id, 'country_id' => $country->id, 'name' => 'KSA Co']);
        $this->jeddah = Branch::create(['company_id' => $company->id, 'country_id' => $country->id, 'name' => 'Jeddah', 'code' => 'JED', 'type' => 'branch']);
        $this->riyadh = Branch::create(['company_id' => $company->id, 'country_id' => $country->id, 'name' => 'Riyadh', 'code' => 'RUH', 'type' => 'hq']);

        $currency = Currency::create(['code' => 'SAR', 'name' => 'Saudi Riyal', 'symbol' => 'SAR']);
        $supplier = Supplier::create(['code' => 'SUP-TEST', 'name' => 'Test Supplier']);
        $category = ProductCategory::create(['code' => 'RICE', 'name' => 'Rice']);
        $uom = UnitOfMeasure::create(['code' => 'KG', 'name' => 'Kilogram']);
        $product = Product::create(['category_id' => $category->id, 'sku' => 'RICE-TEST', 'name' => 'Test Rice', 'default_uom_id' => $uom->id]);

        $makePo = fn (Branch $branch, string $status) => PurchaseOrder::create([
            'po_number' => "PO-{$branch->code}-".uniqid(),
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'supplier_id' => $supplier->id,
            'order_date' => now(),
            'currency_id' => $currency->id,
            'payment_type' => 'CASH',
            'status' => $status,
            'total_sar_amount' => 1000,
            'created_by' => User::factory()->create()->id,
        ]);

        $makePo($this->jeddah, 'PENDING_APPROVAL');
        $makePo($this->riyadh, 'PENDING_APPROVAL');

        Shipment::create([
            'bl_number' => 'BL-1',
            'supplier_id' => $supplier->id,
            'company_id' => $company->id,
            'branch_id' => $this->jeddah->id,
            'status' => 'PENDING',
            'created_by' => User::factory()->create()->id,
        ]);
    }

    public function test_branch_scoped_user_only_sees_their_branchs_kpis(): void
    {
        $role = Role::findOrCreate('Branch Manager', 'web');
        $role->givePermissionTo(Permission::findOrCreate('reports.view', 'web'));

        $user = User::factory()->create(['branch_id' => $this->jeddah->id]);
        $user->assignRole($role);
        OrgScopeAssignment::create(['user_id' => $user->id, 'scope_type' => 'branch', 'scope_id' => $this->jeddah->id]);

        Sanctum::actingAs($user);

        $response = $this->getJson('/api/v1/dashboard/summary');

        $response->assertOk()
            ->assertJsonPath('pending_purchase_orders_count', 1)
            ->assertJsonPath('pending_shipments_count', 1);
    }

    public function test_global_scoped_user_sees_all_branches_kpis(): void
    {
        $user = User::factory()->create();
        OrgScopeAssignment::create(['user_id' => $user->id, 'scope_type' => 'global']);

        Sanctum::actingAs($user);

        $response = $this->getJson('/api/v1/dashboard/summary');

        $response->assertOk()->assertJsonPath('pending_purchase_orders_count', 2);
    }

    public function test_summary_includes_monthly_totals_and_recent_activity(): void
    {
        $user = User::factory()->create();
        OrgScopeAssignment::create(['user_id' => $user->id, 'scope_type' => 'global']);

        Sanctum::actingAs($user);

        $response = $this->getJson('/api/v1/dashboard/summary');

        $response->assertOk();
        $this->assertCount(6, $response->json('monthly_purchase_totals'));
        $this->assertNotEmpty($response->json('recent_activity'));
    }

    public function test_branch_scoped_user_only_sees_activity_for_their_own_branch(): void
    {
        $role = Role::findOrCreate('Branch Manager', 'web');

        $user = User::factory()->create(['branch_id' => $this->jeddah->id]);
        $user->assignRole($role);
        OrgScopeAssignment::create(['user_id' => $user->id, 'scope_type' => 'branch', 'scope_id' => $this->jeddah->id]);

        Sanctum::actingAs($user);

        $activity = $this->getJson('/api/v1/dashboard/summary')->json('recent_activity');

        // Riyadh's PO must never surface in a Jeddah-scoped activity feed.
        $riyadhPo = PurchaseOrder::withoutGlobalScopes()->where('branch_id', $this->riyadh->id)->first();
        $this->assertFalse(collect($activity)->contains('subject_label', $riyadhPo->po_number));
    }
}
