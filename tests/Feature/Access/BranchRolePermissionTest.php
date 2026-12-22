<?php

namespace Tests\Feature\Access;

use App\Models\User;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Company;
use App\Modules\Organization\Models\Country;
use App\Modules\Organization\Models\Region;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class BranchRolePermissionTest extends TestCase
{
    use RefreshDatabase;

    private Branch $jeddah;

    private Branch $riyadh;

    private Role $officer;

    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $region = Region::create(['code' => 'MEA', 'name' => 'Middle East']);
        $country = Country::create(['iso2' => 'SA', 'iso3' => 'SAU', 'name' => 'Saudi Arabia', 'region_id' => $region->id]);
        $company = Company::create(['region_id' => $region->id, 'country_id' => $country->id, 'name' => 'KSA Co']);
        $this->jeddah = Branch::create(['company_id' => $company->id, 'country_id' => $country->id, 'name' => 'Jeddah', 'code' => 'JED', 'type' => 'hq']);
        $this->riyadh = Branch::create(['company_id' => $company->id, 'country_id' => $country->id, 'name' => 'Riyadh', 'code' => 'RUH', 'type' => 'branch']);

        foreach (['products.view', 'products.manage', 'organization.manage-roles'] as $permission) {
            Permission::findOrCreate($permission, 'web');
        }

        $this->officer = Role::findOrCreate('Officer', 'web');
        $this->officer->givePermissionTo('products.view');

        $superAdminRole = Role::findOrCreate('Super Admin', 'web');
        $superAdminRole->syncPermissions(Permission::all());
        $this->superAdmin = User::factory()->create();
        $this->superAdmin->assignRole($superAdminRole);
    }

    private function officerIn(Branch $branch): User
    {
        $user = User::factory()->create(['branch_id' => $branch->id]);
        $user->assignRole($this->officer);

        return $user;
    }

    private function url(): string
    {
        return "/api/v1/roles/{$this->officer->id}/permissions";
    }

    public function test_the_same_role_can_have_different_permissions_in_each_branch(): void
    {
        $jeddahOfficer = $this->officerIn($this->jeddah);
        $riyadhOfficer = $this->officerIn($this->riyadh);

        Sanctum::actingAs($this->superAdmin);
        $this->putJson($this->url(), ['branch_id' => $this->jeddah->id, 'permissions' => ['products.manage']])->assertOk();

        $this->assertTrue($jeddahOfficer->fresh()->can('products.manage'));
        $this->assertFalse($jeddahOfficer->fresh()->can('products.view'));
        $this->assertTrue($riyadhOfficer->fresh()->can('products.view'));
        $this->assertFalse($riyadhOfficer->fresh()->can('products.manage'));

        // The app's own screens receive the same, branch-aware list.
        Sanctum::actingAs($jeddahOfficer->fresh());
        $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('permissions', ['products.manage']);
        $this->getJson('/api/v1/products')->assertForbidden();

        Sanctum::actingAs($this->superAdmin);
        $this->deleteJson($this->url()."?branch_id={$this->jeddah->id}")->assertOk();
        $this->assertTrue($jeddahOfficer->fresh()->can('products.view'));
    }

    public function test_a_branch_can_take_every_permission_away_and_defaults_can_be_changed(): void
    {
        $jeddahOfficer = $this->officerIn($this->jeddah);
        $riyadhOfficer = $this->officerIn($this->riyadh);
        Sanctum::actingAs($this->superAdmin);

        $this->putJson($this->url(), ['branch_id' => $this->jeddah->id, 'permissions' => []])->assertOk();
        $this->putJson($this->url(), ['branch_id' => null, 'permissions' => ['products.view', 'products.manage']])->assertOk();

        $this->assertFalse($jeddahOfficer->fresh()->can('products.view'));
        $this->assertTrue($riyadhOfficer->fresh()->can('products.manage'));
    }

    public function test_the_default_list_names_the_branches_a_change_there_does_not_reach(): void
    {
        Sanctum::actingAs($this->superAdmin);
        $this->putJson($this->url(), ['branch_id' => $this->riyadh->id, 'permissions' => []])->assertOk();

        $officer = collect($this->getJson('/api/v1/roles')->assertOk()->json('data'))->firstWhere('name', 'Officer');
        $this->assertSame([['id' => $this->riyadh->id, 'name' => 'Riyadh']], $officer['custom_branches']);
        $this->assertSame(0, $officer['users_count']);

        $this->officerIn($this->jeddah);
        $officer = collect($this->getJson('/api/v1/roles')->json('data'))->firstWhere('name', 'Officer');
        $this->assertSame(1, $officer['users_count']);
    }

    public function test_only_a_super_admin_can_change_permissions_and_never_their_own_role(): void
    {
        $manager = User::factory()->create();
        $manager->givePermissionTo('organization.manage-roles');
        Sanctum::actingAs($manager);

        $this->putJson($this->url(), ['branch_id' => null, 'permissions' => ['products.manage']])->assertForbidden();

        Sanctum::actingAs($this->superAdmin);
        $superAdminRole = Role::findByName('Super Admin', 'web');

        $this->putJson("/api/v1/roles/{$superAdminRole->id}/permissions", ['branch_id' => $this->jeddah->id, 'permissions' => []])
            ->assertStatus(422);
        $this->assertTrue($this->superAdmin->fresh()->can('organization.manage-roles'));
    }
}
