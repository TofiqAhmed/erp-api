<?php

namespace Tests\Feature\Access;

use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class RoleListOrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_roles_list_is_sorted_by_org_hierarchy_not_creation_order(): void
    {
        // In the real dev database, CEO and the operational roles were
        // added to the catalog in later seeder runs, after the first roles —
        // so by creation/id order they'd sort at the bottom. This confirms
        // the API output follows the intended org hierarchy regardless of
        // the roles table's own insertion order.
        $this->seed(RolesAndPermissionsSeeder::class);

        $user = User::factory()->create();
        $user->assignRole('Super Admin');
        $user->givePermissionTo(Permission::findOrCreate('organization.manage-roles', 'web'));
        Sanctum::actingAs($user);

        $response = $this->getJson('/api/v1/roles')->assertOk();
        $names = collect($response->json('data'))->pluck('name')->all();

        $this->assertSame([
            'Super Admin',
            'CEO',
            'Regional Director',
            'Country Manager',
            'Branch Manager',
            'Procurement/Import Officer',
            'Warehouse/Logistics Officer',
            'Data Entry Operator',
            'Warehouse Staff',
            'Inventory Counter',
            'Labour',
            'Sales & Marketing Manager',
            'Sales Executive',
            'Sales Invoicing Officer',
            'Cash Officer',
            'Driver',
            'Human Resource',
            'Executive Accountant',
            'Accountant',
            'Tally Agent',
        ], $names);
    }

    public function test_role_options_are_open_to_user_managers_without_role_permissions(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        // Like a CEO: can manage users, cannot manage roles.
        $user = User::factory()->create();
        $user->givePermissionTo(Permission::findOrCreate('organization.manage-users', 'web'));
        Sanctum::actingAs($user);

        $response = $this->getJson('/api/v1/roles/options')->assertOk();

        $this->assertSame('CEO', $response->json('data.0'));
        $this->assertNotContains('Super Admin', $response->json('data'));
        $this->assertContains('Data Entry Operator', $response->json('data'));
        // Names only, never what a role may do.
        $this->assertIsString($response->json('data.0'));
        $this->getJson('/api/v1/roles')->assertForbidden();
    }

    public function test_role_options_are_forbidden_to_everyone_else(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/roles/options')->assertForbidden();
    }

    public function test_an_unlisted_role_sorts_after_every_known_role(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        Role::findOrCreate('Some Brand New Role', 'web');

        $user = User::factory()->create();
        $user->givePermissionTo(Permission::findOrCreate('organization.manage-roles', 'web'));
        Sanctum::actingAs($user);

        $response = $this->getJson('/api/v1/roles')->assertOk();
        $names = collect($response->json('data'))->pluck('name')->all();

        $this->assertSame('Some Brand New Role', end($names));
    }
}
