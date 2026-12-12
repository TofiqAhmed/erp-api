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
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class UserFromEmployeeTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_user_added_for_an_employee_is_linked_to_them(): void
    {
        $region = Region::create(['code' => 'MEA', 'name' => 'Middle East']);
        $country = Country::create(['iso2' => 'SA', 'iso3' => 'SAU', 'name' => 'Saudi Arabia', 'region_id' => $region->id]);
        $company = Company::create(['region_id' => $region->id, 'country_id' => $country->id, 'name' => 'KSA Co']);
        $branch = Branch::create(['company_id' => $company->id, 'country_id' => $country->id, 'name' => 'Jeddah', 'code' => 'JED', 'type' => 'branch']);
        Role::findOrCreate('Warehouse Staff', 'web');

        $admin = User::factory()->create();
        $admin->givePermissionTo(
            Permission::findOrCreate('organization.manage-users', 'web'),
            Permission::findOrCreate('hr.view', 'web'),
        );
        OrgScopeAssignment::create(['user_id' => $admin->id, 'scope_type' => 'global', 'scope_id' => null]);
        Sanctum::actingAs($admin);

        $employee = Employee::create([
            'branch_id' => $branch->id, 'employee_code' => 'E-1', 'name' => 'Ali Khan', 'status' => 'on_leave',
            'joining_date' => '2020-01-01', 'basic_salary' => 5000,
        ]);
        $payload = [
            'name' => 'Ali Khan', 'email' => 'ali@example.test', 'password' => 'Secret#123', 'role' => 'Warehouse Staff',
            'employee_id' => $employee->id, 'org_scope' => ['scope_type' => 'branch', 'scope_id' => $branch->id],
        ];

        $this->postJson('/api/v1/users', $payload)->assertCreated();

        $user = User::where('email', 'ali@example.test')->firstOrFail();
        $this->assertSame($user->id, $employee->refresh()->user_id);
        $this->assertSame('ali@example.test', $employee->email);
        // An employee who is not active cannot sign in.
        $this->assertFalse($user->is_active);

        $this->postJson('/api/v1/users', [...$payload, 'email' => 'second@example.test'])
            ->assertJsonValidationErrors(['employee_id']);
    }
}
