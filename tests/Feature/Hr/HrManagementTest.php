<?php

namespace Tests\Feature\Hr;

use App\Models\User;
use App\Modules\Access\Models\OrgScopeAssignment;
use App\Modules\Hr\Models\Employee;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Company;
use App\Modules\Organization\Models\Country;
use App\Modules\Organization\Models\Region;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class HrManagementTest extends TestCase
{
    use RefreshDatabase;

    private Branch $jeddah;

    private Branch $riyadh;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-15');
        $region = Region::create(['code' => 'MEA', 'name' => 'Middle East']);
        $country = Country::create(['iso2' => 'SA', 'iso3' => 'SAU', 'name' => 'Saudi Arabia', 'region_id' => $region->id]);
        $company = Company::create(['region_id' => $region->id, 'country_id' => $country->id, 'name' => 'KSA Co']);
        $this->jeddah = Branch::create(['company_id' => $company->id, 'country_id' => $country->id, 'name' => 'Jeddah', 'code' => 'JED', 'type' => 'branch']);
        $this->riyadh = Branch::create(['company_id' => $company->id, 'country_id' => $country->id, 'name' => 'Riyadh', 'code' => 'RUH', 'type' => 'branch']);
    }

    private function actingAsHr(?Branch $branch = null): void
    {
        $user = User::factory()->create();
        $user->assignRole('Human Resource');
        OrgScopeAssignment::create(['user_id' => $user->id, 'scope_type' => $branch ? 'branch' : 'global', 'scope_id' => $branch?->id]);
        Sanctum::actingAs($user);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return [
            'branch_id' => $this->jeddah->id, 'employee_code' => 'E-1', 'name' => 'Ali', 'is_saudi' => false,
            'joining_date' => '2020-01-01', 'basic_salary' => 5000, 'housing_allowance' => 1000,
            ...$overrides,
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function employee(array $overrides = []): int
    {
        return $this->postJson('/api/v1/hr/employees', $this->payload($overrides))->assertCreated()->json('data.id');
    }

    public function test_leave_and_tickets_follow_length_of_service_and_nationality(): void
    {
        $this->actingAsHr();
        $expat = $this->employee();
        $saudi = $this->employee(['employee_code' => 'E-2', 'is_saudi' => true]);
        $new = $this->employee(['employee_code' => 'E-3', 'joining_date' => '2026-01-01']);

        // Six completed years: five at 21 days and the sixth at 30.
        $this->getJson("/api/v1/hr/employees/{$expat}")
            ->assertJsonPath('data.service_years', 6)
            ->assertJsonPath('data.leave.allotted', 135)
            ->assertJsonPath('data.ticket.available', 6)
            ->assertJsonPath('data.total_salary', 6000);
        $this->getJson("/api/v1/hr/employees/{$saudi}")->assertJsonPath('data.ticket.eligible', false);
        $this->getJson("/api/v1/hr/employees/{$new}")
            ->assertJsonPath('data.leave.eligible', false)
            ->assertJsonPath('data.ticket.eligible', false);

        $this->postJson("/api/v1/hr/employees/{$saudi}/air-tickets", ['issued_date' => '2026-06-01'])
            ->assertJsonValidationErrors(['issued_date']);
        $this->postJson("/api/v1/hr/employees/{$new}/leaves", ['start_date' => '2026-07-01', 'end_date' => '2026-07-05'])
            ->assertJsonValidationErrors(['start_date']);
    }

    public function test_leave_reduces_the_balance_and_cannot_overlap_or_exceed_it(): void
    {
        $this->actingAsHr();
        $id = $this->employee(['joining_date' => '2025-01-01']);
        $url = "/api/v1/hr/employees/{$id}/leaves";

        $this->postJson($url, ['start_date' => '2026-07-01', 'end_date' => '2026-07-10'])->assertCreated();
        $this->getJson("/api/v1/hr/employees/{$id}")->assertJsonPath('data.leave.balance', 11);
        $this->postJson($url, ['start_date' => '2026-07-10', 'end_date' => '2026-07-11'])->assertJsonValidationErrors(['start_date']);
        $this->postJson($url, ['start_date' => '2026-08-01', 'end_date' => '2026-08-12'])->assertJsonValidationErrors(['end_date']);
    }

    public function test_an_increment_changes_the_salary_but_a_bonus_does_not(): void
    {
        $this->actingAsHr();
        $id = $this->employee();
        $url = "/api/v1/hr/employees/{$id}/salary-adjustments";

        $this->postJson($url, ['type' => 'increment', 'amount' => 500, 'effective_date' => '2026-06-01'])->assertCreated();
        $this->postJson($url, ['type' => 'bonus', 'amount' => 900, 'effective_date' => '2026-12-01'])->assertCreated();
        $this->postJson($url, ['type' => 'increment', 'amount' => 1, 'effective_date' => '2026-12-01'])->assertJsonValidationErrors(['effective_date']);
        $this->assertSame(5500.0, Employee::findOrFail($id)->basic_salary);

        $this->putJson("/api/v1/hr/employees/{$id}", $this->payload(['basic_salary' => 7000]))->assertJsonValidationErrors(['basic_salary']);

        $increment = Employee::findOrFail($id)->salaryAdjustments()->where('type', 'increment')->value('id');
        $this->deleteJson("{$url}/{$increment}")->assertNoContent();
        $this->assertSame(5000.0, Employee::findOrFail($id)->basic_salary);
    }

    public function test_hr_is_limited_to_its_branches_and_others_are_refused(): void
    {
        $this->actingAsHr();
        $elsewhere = $this->employee(['branch_id' => $this->riyadh->id]);

        $this->actingAsHr($this->jeddah);
        $this->getJson('/api/v1/hr/employees')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/hr/employees/{$elsewhere}")->assertNotFound();
        $this->postJson('/api/v1/hr/employees', $this->payload(['employee_code' => 'E-9', 'branch_id' => $this->riyadh->id]))
            ->assertJsonValidationErrors(['branch_id']);
        $this->putJson('/api/v1/hr/settings', [])->assertForbidden();

        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/v1/hr/employees')->assertForbidden();
    }
}
