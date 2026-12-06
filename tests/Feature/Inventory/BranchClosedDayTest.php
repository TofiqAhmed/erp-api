<?php

namespace Tests\Feature\Inventory;

use App\Models\User;
use App\Modules\Access\Models\OrgScopeAssignment;
use App\Modules\Inventory\Models\BranchClosedDay;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Company;
use App\Modules\Organization\Models\Country;
use App\Modules\Organization\Models\Region;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class BranchClosedDayTest extends TestCase
{
    use RefreshDatabase;

    private Branch $jeddah;

    private Branch $riyadh;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();

        $region = Region::create(['code' => 'MEA', 'name' => 'Middle East']);
        $country = Country::create(['iso2' => 'SA', 'iso3' => 'SAU', 'name' => 'Saudi Arabia', 'region_id' => $region->id]);
        $company = Company::create(['region_id' => $region->id, 'country_id' => $country->id, 'name' => 'KSA Co']);
        $this->jeddah = Branch::create(['company_id' => $company->id, 'country_id' => $country->id, 'name' => 'Jeddah', 'code' => 'JED', 'type' => 'branch']);
        $this->riyadh = Branch::create(['company_id' => $company->id, 'country_id' => $country->id, 'name' => 'Riyadh', 'code' => 'RUH', 'type' => 'branch']);

        $this->operator = User::factory()->create(['branch_id' => $this->jeddah->id]);
        $this->operator->givePermissionTo(Permission::findOrCreate('inventory.receive', 'web'));
        OrgScopeAssignment::create(['user_id' => $this->operator->id, 'scope_type' => 'branch', 'scope_id' => $this->jeddah->id]);
    }

    public function test_a_single_closed_day_is_added(): void
    {
        Sanctum::actingAs($this->operator);

        $this->postJson('/api/v1/sales/closed-days', ['branch_id' => $this->jeddah->id, 'from' => '2026-11-25', 'reason' => 'National day'])
            ->assertCreated()
            ->assertJsonPath('created.0', '2026-11-25');

        $this->assertDatabaseHas('branch_closed_days', ['branch_id' => $this->jeddah->id, 'closed_date' => '2026-11-25', 'reason' => 'National day']);
    }

    public function test_a_range_skips_fridays_and_days_already_closed(): void
    {
        BranchClosedDay::create(['branch_id' => $this->jeddah->id, 'closed_date' => '2026-11-29', 'created_by' => $this->operator->id]);

        Sanctum::actingAs($this->operator);

        // Thu 26 Nov .. Sun 29 Nov: the Friday (27th) and the already closed 29th are skipped.
        $this->postJson('/api/v1/sales/closed-days', ['branch_id' => $this->jeddah->id, 'from' => '2026-11-26', 'to' => '2026-11-29'])
            ->assertCreated()
            ->assertJsonPath('created', ['2026-11-26', '2026-11-28']);

        $this->assertDatabaseCount('branch_closed_days', 3);
    }

    public function test_a_run_longer_than_a_month_is_refused(): void
    {
        Sanctum::actingAs($this->operator);

        $this->postJson('/api/v1/sales/closed-days', ['branch_id' => $this->jeddah->id, 'from' => '2026-01-01', 'to' => '2026-03-01'])
            ->assertUnprocessable();
    }

    public function test_a_closed_day_can_be_removed(): void
    {
        $day = BranchClosedDay::create(['branch_id' => $this->jeddah->id, 'closed_date' => '2026-11-25', 'created_by' => $this->operator->id]);

        Sanctum::actingAs($this->operator);

        $this->deleteJson("/api/v1/sales/closed-days/{$day->id}")->assertNoContent();
        $this->assertDatabaseCount('branch_closed_days', 0);
    }

    public function test_another_branchs_days_cannot_be_touched(): void
    {
        $day = BranchClosedDay::create(['branch_id' => $this->riyadh->id, 'closed_date' => '2026-11-25', 'created_by' => $this->operator->id]);

        Sanctum::actingAs($this->operator);

        $this->postJson('/api/v1/sales/closed-days', ['branch_id' => $this->riyadh->id, 'from' => '2026-11-26'])->assertForbidden();
        $this->deleteJson("/api/v1/sales/closed-days/{$day->id}")->assertForbidden();
    }

    public function test_it_requires_the_receive_permission(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/v1/sales/closed-days', ['branch_id' => $this->jeddah->id, 'from' => '2026-11-25'])->assertForbidden();
    }
}
