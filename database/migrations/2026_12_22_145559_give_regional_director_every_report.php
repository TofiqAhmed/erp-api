<?php

use App\Modules\Access\Models\BranchRolePermission;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Regional Directors see every report, for now. The sales and stock
 * reports read Tally data, so they also need to view sales and stock.
 * Added to the role and to each branch's own list for it; nothing is
 * taken away.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        'reports.view', 'reports.orders', 'reports.sales', 'reports.inventory', 'reports.payments',
        'reports.suppliers', 'reports.employee-documents', 'inventory.view', 'sales.view',
    ];

    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $role = Role::query()->where('name', 'Regional Director')->where('guard_name', 'web')->first();

        if ($role === null) {
            return;
        }

        $permissions = collect(self::PERMISSIONS)->filter(fn (string $name): bool => Permission::query()->where('name', $name)->exists())->values()->all();
        $role->givePermissionTo($permissions);

        BranchRolePermission::query()->where('role_id', $role->id)->get()->each(function (BranchRolePermission $list) use ($permissions): void {
            $list->update(['permissions' => array_values(array_unique([...$list->permissions, ...$permissions]))]);
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Left as they are: the permissions may since have been chosen by hand.
    }
};
