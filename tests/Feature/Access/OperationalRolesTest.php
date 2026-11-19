<?php

namespace Tests\Feature\Access;

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class OperationalRolesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
    }

    /**
     * @return array<string, array{0: string, 1: list<string>}>
     */
    public static function roles(): array
    {
        return [
            'Sales Executive' => ['Sales Executive', ['products.view', 'reports.view']],
            'Sales Invoicing & Cash Officer' => ['Sales Invoicing & Cash Officer', ['purchase-orders.view', 'shipments.view', 'reports.view']],
            'Warehouse Staff' => ['Warehouse Staff', ['inventory.view', 'inventory.receive']],
            'Driver' => ['Driver', ['shipments.view']],
            'Loader' => ['Loader', ['inventory.view']],
        ];
    }

    /**
     * @param  list<string>  $expectedPermissions
     */
    #[DataProvider('roles')]
    public function test_role_has_exactly_the_expected_permissions(string $roleName, array $expectedPermissions): void
    {
        $role = Role::findByName($roleName, 'web');

        $this->assertEqualsCanonicalizing(
            $expectedPermissions,
            $role->permissions->pluck('name')->all(),
            "{$roleName} should have exactly: ".implode(', ', $expectedPermissions)
        );
    }

    public function test_none_of_the_operational_roles_can_manage_users_or_roles(): void
    {
        foreach (array_column(self::roles(), 0) as $roleName) {
            $role = Role::findByName($roleName, 'web');
            $permissions = $role->permissions->pluck('name')->all();

            $this->assertNotContains('organization.manage-users', $permissions, "{$roleName} should not manage users.");
            $this->assertNotContains('organization.manage-roles', $permissions, "{$roleName} should not manage roles.");
        }
    }
}
