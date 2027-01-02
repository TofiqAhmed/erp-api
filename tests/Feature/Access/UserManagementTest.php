<?php

namespace Tests\Feature\Access;

use App\Models\User;
use App\Modules\Access\Models\OrgScopeAssignment;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Company;
use App\Modules\Organization\Models\Country;
use App\Modules\Organization\Models\Region;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class UserManagementTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Branch $jeddah;

    private Branch $riyadh;

    protected function setUp(): void
    {
        parent::setUp();

        $region = Region::create(['code' => 'MEA', 'name' => 'Middle East']);
        $country = Country::create(['iso2' => 'SA', 'iso3' => 'SAU', 'name' => 'Saudi Arabia', 'region_id' => $region->id]);
        $this->company = Company::create(['region_id' => $region->id, 'country_id' => $country->id, 'name' => 'KSA Co']);
        $this->jeddah = Branch::create(['company_id' => $this->company->id, 'country_id' => $country->id, 'name' => 'Jeddah', 'code' => 'JED', 'type' => 'branch']);
        $this->riyadh = Branch::create(['company_id' => $this->company->id, 'country_id' => $country->id, 'name' => 'Riyadh', 'code' => 'RUH', 'type' => 'branch']);

        Role::findOrCreate('Data Entry Operator', 'web');
        Role::findOrCreate('Branch Manager', 'web');
    }

    private function userManager(?Branch $branch = null): User
    {
        $manager = User::factory()->create(['branch_id' => $branch?->id]);
        $manager->givePermissionTo(Permission::findOrCreate('organization.manage-users', 'web'));
        OrgScopeAssignment::create($branch === null
            ? ['user_id' => $manager->id, 'scope_type' => 'global']
            : ['user_id' => $manager->id, 'scope_type' => 'branch', 'scope_id' => $branch->id]);

        return $manager;
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return [
            'name' => 'Sara Khan',
            'email' => 'sara@example.com',
            'password' => 'Secret123',
            'employee_code' => 'EMP-7',
            'role' => 'Data Entry Operator',
            'is_active' => true,
            'company_id' => $this->company->id,
            'branch_id' => $this->jeddah->id,
            'org_scope' => ['scope_type' => 'branch', 'scope_id' => $this->jeddah->id],
            ...$overrides,
        ];
    }

    public function test_a_user_is_created_with_a_role_branch_and_access_scope(): void
    {
        Sanctum::actingAs($this->userManager());

        $this->postJson('/api/v1/users', $this->payload())
            ->assertCreated()
            ->assertJsonPath('data.name', 'Sara Khan')
            ->assertJsonPath('data.roles.0', 'Data Entry Operator')
            ->assertJsonPath('data.branch_id', $this->jeddah->id)
            ->assertJsonPath('data.org_scope.scope_type', 'branch')
            ->assertJsonPath('data.org_scope.scope_id', $this->jeddah->id);

        $user = User::where('email', 'sara@example.com')->first();
        $this->assertTrue($user->hasRole('Data Entry Operator'));
        $this->assertTrue(password_verify('Secret123', $user->password));
        $this->assertDatabaseHas('org_scope_assignments', ['user_id' => $user->id, 'scope_type' => 'branch', 'scope_id' => $this->jeddah->id]);
    }

    public function test_a_global_user_can_be_created_by_someone_with_global_access(): void
    {
        Sanctum::actingAs($this->userManager());

        $this->postJson('/api/v1/users', $this->payload(['branch_id' => null, 'company_id' => null, 'org_scope' => ['scope_type' => 'global']]))
            ->assertCreated()
            ->assertJsonPath('data.org_scope.scope_type', 'global');
    }

    public function test_creating_validates_email_uniqueness_password_and_role(): void
    {
        User::factory()->create(['email' => 'sara@example.com']);
        Sanctum::actingAs($this->userManager());

        $this->postJson('/api/v1/users', $this->payload(['password' => 'short', 'role' => 'No Such Role']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email', 'password', 'role']);
    }

    public function test_a_branch_limited_manager_cannot_grant_wider_access_than_their_own(): void
    {
        Sanctum::actingAs($this->userManager($this->jeddah));

        $this->postJson('/api/v1/users', $this->payload(['branch_id' => null, 'company_id' => null, 'org_scope' => ['scope_type' => 'global']]))
            ->assertForbidden();

        $this->postJson('/api/v1/users', $this->payload(['branch_id' => $this->riyadh->id, 'org_scope' => ['scope_type' => 'branch', 'scope_id' => $this->riyadh->id]]))
            ->assertForbidden();

        $this->postJson('/api/v1/users', $this->payload())->assertCreated();
    }

    public function test_updating_changes_details_and_role_and_keeps_the_password_unless_given(): void
    {
        Sanctum::actingAs($this->userManager());
        $id = $this->postJson('/api/v1/users', $this->payload())->json('data.id');

        $this->putJson("/api/v1/users/{$id}", ['name' => 'Sara K. Khan', 'role' => 'Branch Manager', 'is_active' => false])
            ->assertOk()
            ->assertJsonPath('data.name', 'Sara K. Khan')
            ->assertJsonPath('data.roles.0', 'Branch Manager')
            ->assertJsonPath('data.is_active', false);

        $user = User::find($id);
        $this->assertTrue(password_verify('Secret123', $user->password));
        $this->assertCount(1, $user->roles);

        $this->putJson("/api/v1/users/{$id}", ['password' => 'NewSecret456'])->assertOk();
        $this->assertTrue(password_verify('NewSecret456', User::find($id)->fresh()->password));
    }

    public function test_updating_the_access_scope_replaces_the_old_one(): void
    {
        Sanctum::actingAs($this->userManager());
        $id = $this->postJson('/api/v1/users', $this->payload())->json('data.id');

        $this->putJson("/api/v1/users/{$id}", [
            'branch_id' => $this->riyadh->id,
            'company_id' => $this->company->id,
            'org_scope' => ['scope_type' => 'branch', 'scope_id' => $this->riyadh->id],
        ])->assertOk()->assertJsonPath('data.org_scope.scope_id', $this->riyadh->id);

        $this->assertDatabaseCount('org_scope_assignments', 2); // the manager's own + this user's single one
        $this->assertDatabaseHas('org_scope_assignments', ['user_id' => $id, 'scope_id' => $this->riyadh->id]);
        $this->assertDatabaseMissing('org_scope_assignments', ['user_id' => $id, 'scope_id' => $this->jeddah->id]);
    }

    public function test_updating_keeps_the_users_own_email_without_a_uniqueness_error(): void
    {
        Sanctum::actingAs($this->userManager());
        $id = $this->postJson('/api/v1/users', $this->payload())->json('data.id');

        $this->putJson("/api/v1/users/{$id}", ['email' => 'sara@example.com', 'name' => 'Sara'])->assertOk();
    }

    public function test_the_users_list_includes_each_users_access_scope(): void
    {
        Sanctum::actingAs($this->userManager());
        $this->postJson('/api/v1/users', $this->payload());

        $row = collect($this->getJson('/api/v1/users')->assertOk()->json('data'))->firstWhere('email', 'sara@example.com');

        $this->assertSame('branch', $row['org_scope']['scope_type']);
    }

    public function test_it_requires_the_manage_users_permission(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/v1/users', $this->payload())->assertForbidden();
    }

    public function test_a_user_can_hold_several_roles(): void
    {
        Role::findOrCreate('Inventory Counter', 'web');
        Sanctum::actingAs($this->userManager());

        $id = $this->postJson('/api/v1/users', $this->payload(['role' => null, 'roles' => ['Data Entry Operator', 'Inventory Counter']]))
            ->assertCreated()
            ->assertJsonPath('data.roles', ['Data Entry Operator', 'Inventory Counter'])
            ->json('data.id');

        $this->putJson("/api/v1/users/{$id}", ['roles' => ['Inventory Counter']])->assertOk()->assertJsonPath('data.roles', ['Inventory Counter']);
        $this->putJson("/api/v1/users/{$id}", ['roles' => []])->assertUnprocessable();
        $this->putJson("/api/v1/users/{$id}", ['roles' => ['Super Admin']])->assertUnprocessable();
        $this->putJson("/api/v1/users/{$id}", ['name' => 'Sara'])->assertOk()->assertJsonPath('data.roles', ['Inventory Counter']);
    }

    public function test_a_user_manager_cannot_change_their_own_role_or_access(): void
    {
        $manager = $this->userManager($this->jeddah);
        $manager->assignRole('Data Entry Operator');
        Sanctum::actingAs($manager);
        $url = "/api/v1/users/{$manager->id}";
        $scope = ['scope_type' => 'branch', 'scope_id' => $this->jeddah->id];

        $this->putJson($url, ['roles' => ['Branch Manager']])->assertForbidden();
        $this->putJson($url, ['roles' => ['Data Entry Operator', 'Branch Manager']])->assertForbidden();
        $this->assertSame(['Data Entry Operator'], $manager->fresh()->getRoleNames()->all());

        // The form sends everything; what stays the same is no change.
        $this->putJson($url, ['name' => 'New Name', 'roles' => ['Data Entry Operator'], 'branch_id' => $this->jeddah->id, 'org_scope' => $scope])->assertOk();
        $this->assertSame('New Name', $manager->fresh()->name);
    }

    public function test_a_page_cannot_be_asked_for_without_end(): void
    {
        Sanctum::actingAs($this->userManager());

        $this->getJson('/api/v1/users?per_page=999999999')->assertOk()->assertJsonPath('meta.per_page', 5000);
    }
}
