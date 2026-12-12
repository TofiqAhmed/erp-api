<?php

namespace Tests\Feature\Access;

use App\Models\User;
use App\Modules\Access\Models\OrgScopeAssignment;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Company;
use App\Modules\Organization\Models\Country;
use App\Modules\Organization\Models\Region;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class UserDeletionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $admin = User::factory()->create();
        $admin->givePermissionTo(Permission::findOrCreate('organization.manage-users', 'web'));
        OrgScopeAssignment::create(['user_id' => $admin->id, 'scope_type' => 'global', 'scope_id' => null]);
        Sanctum::actingAs($admin);
    }

    public function test_a_user_without_records_is_deleted(): void
    {
        $user = User::factory()->create();

        $this->deleteJson("/api/v1/users/{$user->id}")->assertNoContent();

        $this->assertDatabaseMissing('users', ['id' => $user->id]);
    }

    public function test_a_user_with_records_is_kept_and_the_reason_is_given(): void
    {
        $region = Region::create(['code' => 'MEA', 'name' => 'Middle East']);
        $country = Country::create(['iso2' => 'SA', 'iso3' => 'SAU', 'name' => 'Saudi Arabia', 'region_id' => $region->id]);
        $company = Company::create(['region_id' => $region->id, 'country_id' => $country->id, 'name' => 'KSA Co']);
        $branch = Branch::create(['company_id' => $company->id, 'country_id' => $country->id, 'name' => 'Jeddah', 'code' => 'JED', 'type' => 'branch']);
        $user = User::factory()->create(['name' => 'Ali']);
        DB::table('branch_closed_days')->insert(['branch_id' => $branch->id, 'closed_date' => '2026-01-01', 'created_by' => $user->id]);

        $this->deleteJson("/api/v1/users/{$user->id}")
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Ali has records in the system and cannot be deleted. Deactivate this user instead.');

        $this->assertDatabaseHas('users', ['id' => $user->id]);
    }
}
