<?php

namespace Tests\Feature\Hr;

use App\Models\User;
use App\Modules\Access\Models\OrgScopeAssignment;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Company;
use App\Modules\Organization\Models\Country;
use App\Modules\Organization\Models\Region;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LinkExistingUserTest extends TestCase
{
    use RefreshDatabase;

    public function test_hr_can_pick_a_user_without_an_employee_record(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $admin = User::factory()->create();
        $admin->assignRole('Super Admin');
        OrgScopeAssignment::create(['user_id' => $admin->id, 'scope_type' => 'global']);
        $free = User::factory()->create(['name' => 'Free User']);
        Sanctum::actingAs($admin);

        $emails = $this->getJson('/api/v1/hr/employees/linkable-users')->assertOk()->json('data.*.email');

        $this->assertContains($free->email, $emails);

        // Once linked to an employee, the account is no longer offered.
        $company = Company::create(['name' => 'KSA Co', 'region_id' => ($region = Region::create(['code' => 'MEA', 'name' => 'Middle East']))->id, 'country_id' => ($country = Country::create(['iso2' => 'SA', 'iso3' => 'SAU', 'name' => 'Saudi Arabia', 'region_id' => $region->id]))->id]);
        $branch = Branch::create(['company_id' => $company->id, 'country_id' => $country->id, 'name' => 'Jeddah', 'code' => 'JED', 'type' => 'branch']);
        $this->postJson('/api/v1/hr/employees', [
            'branch_id' => $branch->id, 'name' => $free->name, 'email' => $free->email,
            'is_saudi' => true, 'joining_date' => '2026-01-01',
        ])->assertCreated();

        $this->assertNotContains($free->email, $this->getJson('/api/v1/hr/employees/linkable-users')->json('data.*.email'));

        // Editing an unlinked employee can link one, without switching it on.
        $other = User::factory()->create(['is_active' => false]);
        $id = $this->postJson('/api/v1/hr/employees', [
            'branch_id' => $branch->id, 'name' => 'Later', 'is_saudi' => true, 'joining_date' => '2026-01-01',
        ])->assertCreated()->json('data.id');
        $code = $this->getJson("/api/v1/hr/employees/{$id}")->json('data.employee_code');
        $this->putJson("/api/v1/hr/employees/{$id}", [
            'branch_id' => $branch->id, 'employee_code' => $code, 'name' => 'Later', 'email' => $other->email,
            'is_saudi' => true, 'joining_date' => '2026-01-01',
        ])->assertOk();
        $this->getJson("/api/v1/hr/employees/{$id}")->assertJsonPath('data.user_id', $other->id);
        $this->assertFalse($other->fresh()->is_active);

        // And that employee is not offered for another user.
        $this->assertTrue($this->getJson('/api/v1/hr/employees')->assertOk()->json('data.0.has_account'));
    }

    public function test_a_super_admin_account_is_hidden_from_others_and_others_are_refused(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $admin = User::factory()->create();
        $admin->assignRole('Super Admin');

        $hr = User::factory()->create();
        $hr->assignRole('Human Resource');
        Sanctum::actingAs($hr);
        $this->assertNotContains(
            $admin->email,
            $this->getJson('/api/v1/hr/employees/linkable-users')->assertOk()->json('data.*.email'),
        );

        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/v1/hr/employees/linkable-users')->assertForbidden();
    }
}
