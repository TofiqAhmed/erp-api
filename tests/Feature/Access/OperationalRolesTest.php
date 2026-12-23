<?php

namespace Tests\Feature\Access;

use App\Models\User;
use App\Modules\Access\Models\OrgScopeAssignment;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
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
            'Sales Executive' => ['Sales Executive', ['products.view', 'reports.view', 'reports.orders', 'reports.sales', 'reports.recovery', 'reports.inventory', 'reports.payments', 'reports.suppliers']],
            'Sales Invoicing Officer' => ['Sales Invoicing Officer', ['sales.view', 'sales.import', 'shipments.view', 'reports.view', 'reports.orders', 'reports.sales', 'reports.recovery', 'reports.inventory', 'reports.payments', 'reports.suppliers']],
            'Cash Officer' => ['Cash Officer', ['sales.view', 'purchase-orders.view', 'reports.view', 'reports.orders', 'reports.sales', 'reports.recovery', 'reports.inventory', 'reports.payments', 'reports.suppliers']],
            'Warehouse Staff' => ['Warehouse Staff', ['inventory.view', 'inventory.receive']],
            'Driver' => ['Driver', ['shipments.view']],
            'Data Entry Operator' => ['Data Entry Operator', ['suppliers.view', 'products.view', 'purchase-orders.view', 'purchase-orders.create', 'shipments.view', 'shipments.manage', 'inventory.view', 'inventory.receive', 'quotes.view', 'quotes.manage']],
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

    public function test_the_invoicing_officer_reaches_sales_without_inventory(): void
    {
        $officer = User::factory()->create();
        $officer->assignRole('Sales Invoicing Officer');
        OrgScopeAssignment::create(['user_id' => $officer->id, 'scope_type' => 'global']);
        Sanctum::actingAs($officer);

        $this->getJson('/api/v1/sales')->assertOk();
        $this->getJson('/api/v1/reports/sales')->assertOk();
        // The report opens with its own permission; the inventory pages stay closed.
        $this->getJson('/api/v1/reports/inventory')->assertOk();
        $this->assertFalse($officer->can('inventory.view'));
        $this->assertFalse($officer->can('inventory.delete-sales'));
    }

    public function test_data_entry_operator_can_key_in_orders_but_not_approve_or_change_master_data(): void
    {
        $permissions = Role::findByName('Data Entry Operator', 'web')->permissions->pluck('name')->all();

        foreach (['purchase-orders.approve', 'purchase-orders.manage', 'suppliers.manage', 'products.manage', 'reports.view'] as $denied) {
            $this->assertNotContains($denied, $permissions, "Data Entry Operator should not have {$denied}.");
        }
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
