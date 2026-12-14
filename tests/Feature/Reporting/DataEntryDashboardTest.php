<?php

namespace Tests\Feature\Reporting;

use App\Models\User;
use App\Modules\Access\Models\OrgScopeAssignment;
use App\Modules\Inventory\Models\BranchClosedDay;
use App\Modules\Inventory\Models\SaleImport;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Company;
use App\Modules\Organization\Models\Country;
use App\Modules\Organization\Models\Currency;
use App\Modules\Organization\Models\Region;
use App\Modules\Procurement\Models\PurchaseOrder;
use App\Modules\Procurement\Models\Supplier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class DataEntryDashboardTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Branch $jeddah;

    private Branch $riyadh;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();

        // A Wednesday, so the Friday before it is 5 days back.
        $this->travelTo(now()->setDate(2026, 12, 2)->setTime(10, 0));

        $region = Region::create(['code' => 'MEA', 'name' => 'Middle East']);
        $country = Country::create(['iso2' => 'SA', 'iso3' => 'SAU', 'name' => 'Saudi Arabia', 'region_id' => $region->id]);
        $this->company = Company::create(['region_id' => $region->id, 'country_id' => $country->id, 'name' => 'KSA Co']);
        $this->jeddah = Branch::create(['company_id' => $this->company->id, 'country_id' => $country->id, 'name' => 'Jeddah', 'code' => 'JED', 'type' => 'branch']);
        $this->riyadh = Branch::create(['company_id' => $this->company->id, 'country_id' => $country->id, 'name' => 'Riyadh', 'code' => 'RUH', 'type' => 'branch']);

        $this->operator = User::factory()->create(['branch_id' => $this->jeddah->id]);
        $this->operator->givePermissionTo(Permission::findOrCreate('inventory.view', 'web'));
        $this->operator->givePermissionTo(Permission::findOrCreate('inventory.receive', 'web'));
        OrgScopeAssignment::create(['user_id' => $this->operator->id, 'scope_type' => 'branch', 'scope_id' => $this->jeddah->id]);
    }

    private function upload(string $date, ?Branch $branch = null): void
    {
        SaleImport::create(['branch_id' => ($branch ?? $this->jeddah)->id, 'sale_date' => $date, 'imported_by' => $this->operator->id]);
    }

    public function test_it_lists_the_days_whose_sales_were_never_uploaded_skipping_fridays_and_closed_days(): void
    {
        // First entry Mon 23 Nov; uploaded 23, 24. Due up to yesterday, Tue 1 Dec.
        $this->upload('2026-11-23');
        $this->upload('2026-11-24');
        // Fri 27 Nov is always off. Sat 28 Nov is marked closed.
        BranchClosedDay::create(['branch_id' => $this->jeddah->id, 'closed_date' => '2026-11-28', 'reason' => 'Holiday', 'created_by' => $this->operator->id]);

        Sanctum::actingAs($this->operator);

        $response = $this->getJson('/api/v1/dashboard/data-entry')->assertOk();

        $branch = $response->json('branches.0');

        // 25, 26 Nov, 29, 30 Nov and 1 Dec are missing.
        $this->assertSame(['2026-11-25', '2026-11-26', '2026-11-29', '2026-11-30', '2026-12-01'], $branch['missing_dates']);
        $this->assertSame(5, $branch['missing_days']);
        // Expected: 23-26 Nov (4) + 29 Nov-1 Dec (3) = 7 days; 2 uploaded.
        $this->assertSame(7, $branch['expected_days']);
        $this->assertSame(2, $branch['uploaded_days']);
        $this->assertEquals(28.6, $branch['coverage_pct']);
        $this->assertSame('2026-11-23', $branch['first_upload_date']);
        $this->assertSame('2026-11-24', $branch['last_upload_date']);
        $this->assertSame(8, $branch['days_since_last_upload']);

        $response->assertJsonPath('summary.missing_days', 5);

        $statuses = collect($branch['calendar'])->pluck('status', 'date');
        $this->assertSame('uploaded', $statuses['2026-11-24']);
        $this->assertSame('closed', $statuses['2026-11-27']); // Friday
        $this->assertSame('closed', $statuses['2026-11-28']); // marked closed
        $this->assertSame('missing', $statuses['2026-11-25']);
    }

    public function test_an_upload_on_a_friday_still_counts_and_nothing_is_missing_before_the_first_upload(): void
    {
        $this->upload('2026-11-27'); // a Friday

        Sanctum::actingAs($this->operator);

        $branch = $this->getJson('/api/v1/dashboard/data-entry')->json('branches.0');

        // Starts Friday: Sat 28 .. Tue 1 Dec are all due and missing.
        $this->assertSame(['2026-11-28', '2026-11-29', '2026-11-30', '2026-12-01'], $branch['missing_dates']);
    }

    public function test_a_branch_with_no_uploads_yet_has_no_missing_days(): void
    {
        Sanctum::actingAs($this->operator);

        $branch = $this->getJson('/api/v1/dashboard/data-entry')->assertOk()->json('branches.0');

        $this->assertNull($branch['first_upload_date']);
        $this->assertSame(0, $branch['missing_days']);
        $this->assertNull($branch['coverage_pct']);
    }

    public function test_it_only_shows_the_operators_own_branch(): void
    {
        $this->upload('2026-11-23');
        $this->upload('2026-11-01', $this->riyadh);

        Sanctum::actingAs($this->operator);

        $this->getJson('/api/v1/dashboard/data-entry')->assertOk()->assertJsonCount(1, 'branches')
            ->assertJsonPath('branches.0.branch.code', 'JED');
    }

    public function test_it_counts_what_the_operator_keyed_in_and_charts_it_by_week(): void
    {
        $currency = Currency::create(['code' => 'AED', 'name' => 'UAE Dirham', 'symbol' => 'AED']);
        $supplier = Supplier::create(['code' => 'SUP-1', 'name' => 'Alpha']);
        $other = User::factory()->create();

        $order = fn (User $by, string $status) => PurchaseOrder::create([
            'po_number' => 'PO-'.uniqid(), 'company_id' => $this->company->id, 'branch_id' => $this->jeddah->id,
            'supplier_id' => $supplier->id, 'order_date' => today(), 'currency_id' => $currency->id,
            'payment_type' => 'CASH', 'status' => $status, 'created_by' => $by->id,
        ]);

        $order($this->operator, 'DRAFT');
        $order($this->operator, 'APPROVED');
        $order($other, 'DRAFT');
        $this->upload('2026-12-01');

        Sanctum::actingAs($this->operator);

        $response = $this->getJson('/api/v1/dashboard/data-entry')->assertOk()
            ->assertJsonPath('summary.my_orders_this_month', 2)
            ->assertJsonPath('summary.my_draft_orders', 1)
            ->assertJsonPath('summary.uploads_this_month', 1)
            ->assertJsonCount(8, 'weekly');

        // This week (starting Mon 30 Nov): 2 orders by me, 1 upload by me.
        $thisWeek = collect($response->json('weekly'))->last();
        $this->assertSame('2026-11-30', $thisWeek['week_start']);
        $this->assertSame(2, $thisWeek['orders']);
        $this->assertSame(1, $thisWeek['sales_uploads']);
    }

    public function test_someone_who_only_views_sales_can_open_it(): void
    {
        $user = User::factory()->create();
        $user->givePermissionTo(Permission::findOrCreate('sales.view', 'web'));
        Permission::findOrCreate('inventory.view', 'web');
        Sanctum::actingAs($user);

        $this->getJson('/api/v1/dashboard/data-entry')->assertOk();
    }

    public function test_it_requires_inventory_or_sales_view(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/dashboard/data-entry')->assertForbidden();
    }
}
