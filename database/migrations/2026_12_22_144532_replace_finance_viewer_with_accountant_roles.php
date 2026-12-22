<?php

use App\Models\User;
use App\Modules\Access\Models\BranchRolePermission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Finance Viewer gives way to two accounting roles. Accountants read what
 * the books need: Tally sales and stock, orders, shipments, suppliers and
 * every money report, and stock-count results. An Executive Accountant can
 * also approve purchase orders and run stock counts, as the one who fixes
 * stock in Tally after a count.
 */
return new class extends Migration
{
    private const ACCOUNTANT = [
        'suppliers.view', 'products.view', 'purchase-orders.view', 'shipments.view', 'inventory.view', 'sales.view',
        'reports.view', 'reports.orders', 'reports.sales', 'reports.inventory', 'reports.payments', 'reports.suppliers',
        'stock-counts.view',
    ];

    private const EXECUTIVE_ACCOUNTANT = [
        ...self::ACCOUNTANT, 'purchase-orders.approve', 'stock-counts.manage',
    ];

    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $financeViewer = Role::query()->where('name', 'Finance Viewer')->where('guard_name', 'web')->first();

        // Whoever held it keeps the same reading rights, as an Accountant.
        $holders = $financeViewer === null ? [] : User::query()->whereIn('id', DB::table(config('permission.table_names.model_has_roles'))
            ->where('role_id', $financeViewer->id)
            ->where('model_type', (new User)->getMorphClass())
            ->select('model_id'))->get();

        if ($financeViewer !== null) {
            BranchRolePermission::query()->where('role_id', $financeViewer->id)->delete();
        }

        foreach (['Accountant' => self::ACCOUNTANT, 'Executive Accountant' => self::EXECUTIVE_ACCOUNTANT] as $name => $permissions) {
            Role::findOrCreate($name, 'web')->syncPermissions(
                collect($permissions)->filter(fn (string $permission): bool => Permission::query()->where('name', $permission)->exists())->all(),
            );
        }

        foreach ($holders as $user) {
            $user->assignRole('Accountant');
        }

        $financeViewer?->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Not brought back: Finance Viewer's rights are all in Accountant.
    }
};
