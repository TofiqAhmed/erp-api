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
        'purchase-orders' => ['view', 'create', 'edit-pending', 'edit-approved', 'manage', 'approve', 'plan-payments'],
        'shipments' => ['view', 'manage', 'edit-offload'],
        'inventory' => ['view', 'receive'],
        'reports' => ['view', 'orders', 'sales', 'below-cost', 'recovery', 'inventory', 'payments', 'suppliers', 'bills-payable', 'employee-documents', 'stock-count', 'tally-sync'],
        'quotes' => ['view', 'manage'],
        'sales-zones' => ['view', 'manage', 'assign', 'delete-covers'],
        'employees' => ['view', 'create', 'edit', 'delete'],
        'leaves' => ['view-requests', 'view-balances', 'view-rules', 'record-leave', 'edit-balances', 'edit-rules', 'approve'],
        'stock-counts' => ['view', 'count', 'manage', 'delete'],
        'tally-sync' => ['access'],
    ];

    /**
     * One permission per report. reports.view still opens the Reports page and
     * the dashboard figures; each report also needs its own.
     *
     * @var list<string>
     */
    private const REPORT_PERMISSIONS = [
        'reports.orders', 'reports.sales', 'reports.below-cost', 'reports.recovery', 'reports.inventory', 'reports.payments', 'reports.suppliers',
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
            'purchase-orders.view', 'purchase-orders.create', 'purchase-orders.edit-approved', 'purchase-orders.manage', 'purchase-orders.approve',
            'shipments.view', 'shipments.manage', 'inventory.view', 'inventory.receive', 'reports.view', ...self::REPORT_PERMISSIONS, 'reports.bills-payable',
            'quotes.view', 'quotes.manage', 'employees.view', 'employees.create', 'employees.edit', 'employees.delete',
            'reports.employee-documents',
            'leaves.view-requests', 'leaves.view-balances', 'leaves.view-rules',
            'leaves.record-leave', 'leaves.edit-balances', 'leaves.edit-rules', 'leaves.approve',
            'stock-counts.view', 'reports.stock-count', 'stock-counts.manage',
        ],
        'Regional Director' => [
            'organization.manage-users', 'suppliers.view', 'products.view',
            'purchase-orders.view', 'purchase-orders.approve', 'shipments.view',
            'inventory.view', 'reports.view', ...self::REPORT_PERMISSIONS, 'reports.bills-payable', 'reports.employee-documents', 'quotes.view',
        ],
        'Country Manager' => [
            'organization.manage-users', 'suppliers.view', 'products.view',
            'purchase-orders.view', 'purchase-orders.approve', 'shipments.view',
            'inventory.view', 'reports.view', ...self::REPORT_PERMISSIONS, 'reports.bills-payable', 'quotes.view',
            'stock-counts.view', 'reports.stock-count', 'stock-counts.manage',
        ],
        'Branch Manager' => [
            'suppliers.view', 'products.view', 'purchase-orders.view', 'purchase-orders.edit-approved',
            'purchase-orders.approve', 'shipments.view', 'inventory.view', 'reports.view', ...self::REPORT_PERMISSIONS, 'reports.bills-payable',
            'quotes.view', 'quotes.manage', 'stock-counts.view', 'reports.stock-count', 'stock-counts.manage',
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
        'Sales & Marketing Manager' => [
            'products.view', 'reports.view', ...self::REPORT_PERMISSIONS,
        ],
        'Sales Executive' => [
            'products.view',
        ],
        'Sales Invoicing Officer' => [
            'shipments.view', 'reports.view', ...self::REPORT_PERMISSIONS,
        ],
        'Cash Officer' => [
            'purchase-orders.view', 'reports.view', ...self::REPORT_PERMISSIONS,
        ],
        'Driver' => [
            'shipments.view',
        ],

        'Human Resource' => [
            'employees.view', 'employees.create', 'employees.edit', 'employees.delete', 'reports.employee-documents',
            'leaves.view-requests', 'leaves.view-balances', 'leaves.view-rules',
            'leaves.record-leave', 'leaves.edit-balances', 'leaves.edit-rules', 'leaves.approve',
        ],

        // Reads what the books need: Tally sales and stock, orders, shipments,
        // suppliers, every money report and stock-count results.
        'Accountant' => [
            'suppliers.view', 'products.view', 'purchase-orders.view', 'shipments.view', 'inventory.view',
            'reports.view', ...self::REPORT_PERMISSIONS, 'reports.bills-payable', 'stock-counts.view', 'reports.stock-count',
        ],
        // An Accountant who also approves purchase orders and runs stock
        // counts, as the one who fixes stock in Tally after a count.
        'Executive Accountant' => [
            'suppliers.view', 'products.view', 'purchase-orders.view', 'purchase-orders.approve', 'shipments.view',
            'inventory.view', 'reports.view', ...self::REPORT_PERMISSIONS, 'reports.bills-payable',
            'stock-counts.view', 'reports.stock-count', 'stock-counts.manage',
        ],

        // Counts stock in the warehouse when a count is open, blind: never sees the system quantity.
        'Inventory Counter' => [
            'stock-counts.count',
        ],

        // The login left open on the Tally PC: the Tally Sync page and nothing else.
        'Tally Agent' => [
            'tally-sync.access',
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
