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
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class PayrollTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_payroll_goes_from_draft_to_approved_to_paid(): void
    {
        $this->travelTo('2026-06-15');
        $region = Region::create(['code' => 'MEA', 'name' => 'Middle East']);
        $country = Country::create(['iso2' => 'SA', 'iso3' => 'SAU', 'name' => 'Saudi Arabia', 'region_id' => $region->id]);
        $company = Company::create(['region_id' => $region->id, 'country_id' => $country->id, 'name' => 'KSA Co']);
        $branch = Branch::create(['company_id' => $company->id, 'country_id' => $country->id, 'name' => 'Jeddah', 'code' => 'JED', 'type' => 'branch']);

        $employee = Employee::create(['branch_id' => $branch->id, 'employee_code' => 'E-1', 'name' => 'Ali', 'joining_date' => '2024-01-01', 'basic_salary' => 5000, 'housing_allowance' => 1000]);
        Employee::create(['branch_id' => $branch->id, 'employee_code' => 'E-2', 'name' => 'Left', 'joining_date' => '2024-01-01', 'end_date' => '2026-05-31', 'basic_salary' => 4000]);
        $employee->salaryAdjustments()->create(['type' => 'bonus', 'amount' => 500, 'effective_date' => '2026-06-30']);
        $employee->salaryAdjustments()->create(['type' => 'bonus', 'amount' => 900, 'effective_date' => '2026-05-31']);

        $user = User::factory()->create();
        $user->assignRole('Human Resource');
        OrgScopeAssignment::create(['user_id' => $user->id, 'scope_type' => 'global']);
        Sanctum::actingAs($user);

        $payload = ['month' => '2026-06', 'branch_id' => $branch->id];
        $id = $this->postJson('/api/v1/hr/payroll', $payload)->assertCreated()->json('data.id');
        $this->postJson('/api/v1/hr/payroll', $payload)->assertJsonValidationErrors(['month']);
        $url = "/api/v1/hr/payroll/{$id}";

        $item = $this->getJson($url)
            ->assertJsonPath('data.employees', 1)
            ->assertJsonPath('data.total_net', 6500)
            ->json('data.items.0.id');

        $this->putJson("{$url}/items/{$item}", ['deduction' => 200])->assertJsonValidationErrors(['deduction_note']);
        $this->putJson("{$url}/items/{$item}", ['deduction' => 9000, 'deduction_note' => 'x'])->assertJsonValidationErrors(['deduction']);
        $this->putJson("{$url}/items/{$item}", ['deduction' => 200, 'deduction_note' => 'Advance'])->assertOk();

        $payment = ['paid_date' => '2026-06-15', 'payment_method' => 'bank', 'payment_reference' => 'TRX-1'];
        $this->postJson("{$url}/pay", $payment)->assertJsonValidationErrors(['status']);
        // HR prepares; someone else's permission is needed to approve.
        $this->postJson("{$url}/approve")->assertForbidden();
        $user->givePermissionTo(Permission::findByName('hr.approve-payroll', 'web'));
        $this->postJson("{$url}/approve")->assertOk();

        $this->putJson("{$url}/items/{$item}", ['deduction' => 0])->assertJsonValidationErrors(['status']);
        $this->deleteJson($url)->assertJsonValidationErrors(['status']);
        $this->postJson("{$url}/pay", $payment)->assertOk();
        $this->getJson($url)->assertJsonPath('data.status', 'paid')->assertJsonPath('data.total_net', 6300);
    }
}
