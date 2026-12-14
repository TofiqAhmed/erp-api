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
use Illuminate\Support\Carbon;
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
            'joining_date' => '2020-01-01',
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

    public function test_leave_follows_length_of_service(): void
    {
        $this->actingAsHr();
        $expat = $this->employee();
        $saudi = $this->employee(['employee_code' => 'E-2', 'is_saudi' => true]);
        $new = $this->employee(['employee_code' => 'E-3', 'joining_date' => '2026-01-01']);

        // Six completed years: five at 21 days and the sixth at 30.
        $this->getJson("/api/v1/hr/employees/{$expat}")
            ->assertJsonPath('data.service_years', 6)
            ->assertJsonPath('data.leave.allotted', 135);
        $this->getJson("/api/v1/hr/employees/{$new}")->assertJsonPath('data.leave.allotted', 0);

        // A ticket given outside a leave request needs no eligibility.
        $this->postJson("/api/v1/hr/employees/{$saudi}/air-tickets", ['issued_date' => '2026-06-01'])->assertCreated();

        // Leave taken before any is earned leaves the balance in minus.
        $this->postJson("/api/v1/hr/employees/{$new}/leaves", ['start_date' => '2026-07-01', 'end_date' => '2026-07-10'])
            ->assertCreated();
        $this->getJson("/api/v1/hr/employees/{$new}")->assertJsonPath('data.leave.balance', -10);
    }

    public function test_contact_number_country_and_city_are_saved_and_validated(): void
    {
        $this->actingAsHr();
        $id = $this->employee(['phone' => '+966 50 123 4567', 'country' => 'SA', 'city' => 'Jeddah', 'address' => 'Al Rawdah, Street 5']);

        $this->getJson("/api/v1/hr/employees/{$id}")
            ->assertJsonPath('data.phone', '+966 50 123 4567')
            ->assertJsonPath('data.country', 'SA')
            ->assertJsonPath('data.city', 'Jeddah')
            ->assertJsonPath('data.address', 'Al Rawdah, Street 5');

        $this->postJson('/api/v1/hr/employees', $this->payload(['employee_code' => 'E-2', 'phone' => 'abc', 'country' => 'Saudi']))
            ->assertJsonValidationErrors(['phone', 'country']);
    }

    public function test_job_personal_and_bank_details_are_saved_and_validated(): void
    {
        $this->actingAsHr();
        $id = $this->employee([
            'job_title' => 'Chef', 'blood_group' => 'AB+', 'driving_license_expiry_date' => '2028-05-01', 'bank_account_title' => 'Ali Khan', 'bank_account_number' => '608010167519', 'bank_branch_code' => '0045', 'department' => 'Kitchen', 'nationality' => 'PK', 'iban' => 'sa03 8000 0000 6080 1016 7519',
            'contract_type' => 'unlimited', 'contract_end_date' => '2027-01-01', 'health_card_expiry_date' => '2027-03-01',
        ]);
        $saudi = $this->employee(['employee_code' => 'E-2', 'is_saudi' => true]);

        $this->getJson("/api/v1/hr/employees/{$id}")
            ->assertJsonPath('data.department', 'Kitchen')
            ->assertJsonPath('data.blood_group', 'AB+')
            ->assertJsonPath('data.driving_license_expiry_date', '2028-05-01')
            ->assertJsonPath('data.bank_account_title', 'Ali Khan')
            ->assertJsonPath('data.bank_account_number', '608010167519')
            ->assertJsonPath('data.bank_branch_code', '0045')
            ->assertJsonPath('data.nationality', 'PK')
            ->assertJsonPath('data.iban', 'SA0380000000608010167519')
            ->assertJsonPath('data.contract_end_date', null)
            ->assertJsonPath('data.health_card_expiry_date', '2027-03-01');
        $this->getJson("/api/v1/hr/employees/{$saudi}")->assertJsonPath('data.nationality', 'SA');

        $this->postJson('/api/v1/hr/employees', $this->payload([
            'employee_code' => 'E-3', 'nationality' => 'SA', 'gender' => 'x', 'blood_group' => 'C+',
            'date_of_birth' => '2030-01-01', 'probation_end_date' => '2019-01-01',
        ]))->assertJsonValidationErrors(['nationality', 'gender', 'blood_group', 'date_of_birth', 'probation_end_date']);
    }

    public function test_a_deleted_employee_is_hidden_but_kept_and_cannot_sign_in(): void
    {
        $this->actingAsHr();
        $id = $this->employee(['email' => 'ali@example.com']);
        $login = User::factory()->create(['email' => 'ali.login@example.com', 'is_active' => true]);
        Employee::findOrFail($id)->forceFill(['user_id' => $login->id])->save();

        $this->deleteJson("/api/v1/hr/employees/{$id}")->assertNoContent();

        $this->assertSoftDeleted('hr_employees', ['id' => $id]);
        $this->assertFalse($login->refresh()->is_active);
        $this->getJson('/api/v1/hr/employees')->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/hr/employees/{$id}")->assertNotFound();
        $this->postJson('/api/v1/hr/employees', $this->payload(['employee_code' => 'E-2', 'email' => 'ali@example.com']))
            ->assertJsonValidationErrors(['email' => 'This email belongs to a deleted employee.']);
    }

    public function test_working_days_and_the_leave_earned_for_them_are_shown(): void
    {
        $this->travelTo(Carbon::parse('2026-07-01'));
        $this->actingAsHr();
        $id = $this->employee(['joining_date' => '2025-07-01']);

        $this->getJson("/api/v1/hr/employees/{$id}")
            ->assertJsonPath('data.working_days', 365)
            ->assertJsonPath('data.leave.earned_so_far', 21);
    }

    public function test_leave_can_be_earned_day_by_day_from_the_joining_date(): void
    {
        $this->travelTo(Carbon::parse('2026-12-12'));
        $this->actingAsHr();
        $this->putJson('/api/v1/hr/settings', [
            'leave_days' => 21, 'senior_leave_days' => 30, 'senior_after_years' => 5, 'ticket_every_years' => 1,
            'total_leave_days' => 30, 'leave_allotment' => 'as_earned',
        ])->assertOk();
        // Joined 15 Nov: 27 working days, 21 days a year -> 1.55 earned, 1 can be taken.
        $id = $this->employee(['joining_date' => '2026-11-15']);

        $this->getJson("/api/v1/hr/employees/{$id}")
            ->assertJsonPath('data.working_days', 27)
            ->assertJsonPath('data.leave.earned_so_far', 1.6)
            ->assertJsonPath('data.leave.balance', 1)
            ->assertJsonPath('data.leave.eligible', true);
    }

    public function test_only_a_saudi_keeps_a_national_id(): void
    {
        $this->actingAsHr();
        $id = ['national_id_number' => '1012345678', 'national_id_expiry_date' => '2029-01-01'];
        $saudi = $this->employee([...$id, 'is_saudi' => true]);
        $expat = $this->employee([...$id, 'employee_code' => 'E-2']);

        $this->getJson("/api/v1/hr/employees/{$saudi}")
            ->assertJsonPath('data.national_id_number', '1012345678')
            ->assertJsonPath('data.national_id_expiry_date', '2029-01-01');
        $this->getJson("/api/v1/hr/employees/{$expat}")
            ->assertJsonPath('data.national_id_number', null)
            ->assertJsonPath('data.national_id_expiry_date', null);
    }

    public function test_leave_reduces_the_balance_and_cannot_overlap_and_can_go_into_minus(): void
    {
        $this->actingAsHr();
        $id = $this->employee(['joining_date' => '2025-01-01']);
        $url = "/api/v1/hr/employees/{$id}/leaves";

        $this->postJson($url, ['start_date' => '2026-07-01', 'end_date' => '2026-07-10'])->assertCreated();
        $this->getJson("/api/v1/hr/employees/{$id}")->assertJsonPath('data.leave.balance', 11);
        $this->postJson($url, ['start_date' => '2026-07-10', 'end_date' => '2026-07-11'])->assertJsonValidationErrors(['start_date']);
        $this->postJson($url, ['start_date' => '2026-08-01', 'end_date' => '2026-08-21'])->assertCreated();
        $this->getJson("/api/v1/hr/employees/{$id}")->assertJsonPath('data.leave.balance', -10);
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
