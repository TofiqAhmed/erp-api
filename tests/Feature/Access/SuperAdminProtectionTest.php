<?php

namespace Tests\Feature\Access;

use App\Models\User;
use App\Modules\Access\Models\OrgScopeAssignment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SuperAdminProtectionTest extends TestCase
{
    use RefreshDatabase;

    private function userWithRole(string $role): User
    {
        Role::findOrCreate($role, 'web');
        $user = User::factory()->create();
        $user->assignRole($role);
        $user->givePermissionTo(
            Permission::findOrCreate('organization.manage-users', 'web'),
            Permission::findOrCreate('organization.manage-roles', 'web'),
        );
        OrgScopeAssignment::create(['user_id' => $user->id, 'scope_type' => 'global', 'scope_id' => null]);

        return $user;
    }

    /**
     * @return array<string, mixed>
     */
    private function newSuperAdmin(): array
    {
        return [
            'name' => 'Boss', 'email' => 'boss@example.test', 'password' => 'Secret#123',
            'role' => 'Super Admin', 'org_scope' => ['scope_type' => 'global'],
        ];
    }

    public function test_others_cannot_see_give_or_change_the_super_admin_role(): void
    {
        $superAdmin = $this->userWithRole('Super Admin');
        $manager = $this->userWithRole('CEO');
        Sanctum::actingAs($manager);

        $this->assertNotContains('Super Admin', $this->getJson('/api/v1/roles/options')->json('data'));
        $this->assertNotContains('Super Admin', $this->getJson('/api/v1/roles')->json('data.*.name'));
        $this->postJson('/api/v1/users', $this->newSuperAdmin())->assertJsonValidationErrors(['role']);
        $this->putJson("/api/v1/users/{$manager->id}", ['role' => 'Super Admin'])->assertJsonValidationErrors(['role']);
        $this->putJson("/api/v1/users/{$superAdmin->id}", ['is_active' => false])->assertForbidden();
        $this->deleteJson("/api/v1/users/{$superAdmin->id}")->assertForbidden();
        $this->assertTrue($superAdmin->refresh()->isSuperAdmin());
    }

    public function test_a_super_admin_can_see_create_and_edit_super_admins(): void
    {
        $superAdmin = $this->userWithRole('Super Admin');
        $other = $this->userWithRole('Super Admin');
        Sanctum::actingAs($superAdmin);

        $this->assertContains('Super Admin', $this->getJson('/api/v1/roles/options')->json('data'));
        $this->postJson('/api/v1/users', $this->newSuperAdmin())->assertCreated();
        $this->putJson("/api/v1/users/{$other->id}", ['name' => 'Renamed'])->assertOk();
    }
}
