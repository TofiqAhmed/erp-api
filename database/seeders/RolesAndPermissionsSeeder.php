<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class RolesAndPermissionsSeeder extends Seeder
{
    /**
     * The starting Phase 1 permission catalog, grouped by module.
     *
     * @var array<string, list<string>>
     */
    private const PERMISSIONS = [
        'organization' => ['manage-companies', 'manage-branches', 'manage-departments', 'manage-users', 'manage-roles', 'manage-currencies'],
        'suppliers' => ['view', 'manage'],
        'products' => ['view', 'manage'],
        'purchase-orders' => ['view', 'create', 'manage', 'approve'],
        'shipments' => ['view', 'manage'],
        'inventory' => ['view', 'receive', 'delete-sales'],
        'reports' => ['view'],
        'sales' => ['view', 'import'],
        'quotes' => ['view', 'manage'],
        'employees' => ['view', 'create', 'edit', 'delete'],
        'leaves' => ['view-requests', 'view-balances', 'view-rules', 'record-leave', 'edit-balances', 'edit-rules', 'approve'],
    ];

    /**
     * The Phase 1 role set, each mapped to the permission names it grants.
     *
     * @var array<string, list<string>>
     */
    private const ROLES = [
        'Super Admin' => ['*'],
        'CEO' => [
            'organization.manage-branches', 'organization.manage-departments', 'organization.manage-users',
            'organization.manage-currencies',
            'suppliers.view', 'suppliers.manage', 'products.view', 'products.manage',
            'purchase-orders.view', 'purchase-orders.create', 'purchase-orders.manage', 'purchase-orders.approve',
            'shipments.view', 'shipments.manage', 'inventory.view', 'inventory.receive', 'reports.view',
            'quotes.view', 'quotes.manage', 'employees.view', 'employees.create', 'employees.edit', 'employees.delete',
            'leaves.view-requests', 'leaves.view-balances', 'leaves.view-rules',
            'leaves.record-leave', 'leaves.edit-balances', 'leaves.edit-rules', 'leaves.approve',
        ],
        'Regional Director' => [
            'organization.manage-users', 'suppliers.view', 'products.view',
            'purchase-orders.view', 'purchase-orders.approve', 'shipments.view',
            'inventory.view', 'reports.view', 'quotes.view',
        ],
        'Country Manager' => [
            'organization.manage-users', 'suppliers.view', 'products.view',
            'purchase-orders.view', 'purchase-orders.approve', 'shipments.view',
            'inventory.view', 'reports.view', 'quotes.view',
        ],
        'Branch Manager' => [
            'suppliers.view', 'products.view', 'purchase-orders.view',
            'purchase-orders.approve', 'shipments.view', 'inventory.view', 'reports.view',
            'quotes.view', 'quotes.manage',
        ],
        'Procurement/Import Officer' => [
            'suppliers.manage', 'products.manage', 'purchase-orders.view',
            'purchase-orders.create', 'shipments.view', 'quotes.view', 'quotes.manage',
        ],
        'Warehouse/Logistics Officer' => [
            'shipments.view', 'shipments.manage', 'inventory.view', 'inventory.receive',
        ],
        // Keys in orders, shipments and their documents/payments, and uploads the
        // daily Tally sales (inventory.receive). Cannot approve orders, change
        // master data (suppliers/products), see reports or manage users and roles.
        'Data Entry Operator' => [
            'suppliers.view', 'products.view', 'purchase-orders.view', 'purchase-orders.create',
            'shipments.view', 'shipments.manage', 'inventory.view', 'inventory.receive',
            'quotes.view', 'quotes.manage',
        ],

        // Front-line operational roles, one per real department. Several of
        // these (Sales, Tally invoicing/cash collection, driving/loading)
        // don't have a dedicated module in this system yet — Sales/CRM and
        // Distribution are later-phase work, and Tally itself stays the
        // system of record for invoicing. These roles exist now as the RBAC
        // foundation (so the org chart is representable today) and are
        // deliberately minimal until those modules are built.
        'Warehouse Staff' => [
            'inventory.view', 'inventory.receive',
        ],
        'Labour' => [],
        'Sales Executive' => [
            'products.view', 'reports.view',
        ],
        'Salesman' => [
            'products.view',
        ],
        'Sales Invoicing Officer' => [
            'sales.view', 'sales.import', 'shipments.view', 'reports.view',
        ],
        'Cash Officer' => [
            'sales.view', 'purchase-orders.view', 'reports.view',
        ],
        'Driver' => [
            'shipments.view',
        ],

        'Human Resource' => [
            'employees.view', 'employees.create', 'employees.edit', 'employees.delete',
            'leaves.view-requests', 'leaves.view-balances', 'leaves.view-rules',
            'leaves.record-leave', 'leaves.edit-balances', 'leaves.edit-rules', 'leaves.approve',
        ],

        'Finance Viewer' => [
            'purchase-orders.view', 'shipments.view', 'reports.view',
        ],
    ];

    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        foreach (self::PERMISSIONS as $module => $actions) {
            foreach ($actions as $action) {
                Permission::findOrCreate("{$module}.{$action}", 'web');
            }
        }

        foreach (self::ROLES as $roleName => $permissionNames) {
            $role = Role::findOrCreate($roleName, 'web');

            if ($permissionNames === ['*']) {
                $role->syncPermissions(Permission::all());

                continue;
            }

            $role->syncPermissions($permissionNames);
        }
    }
}
