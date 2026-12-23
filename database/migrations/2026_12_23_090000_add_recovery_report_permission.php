<?php

use App\Modules\Access\Models\BranchRolePermission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * The salesman-wise recovery report has its own permission, given to whoever
 * already has the sales report. Nothing is taken away.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $sales = Permission::findOrCreate('reports.sales', 'web');
        $recovery = Permission::findOrCreate('reports.recovery', 'web');

        foreach (Role::query()->whereHas('permissions', fn ($query) => $query->whereKey($sales->id))->get() as $role) {
            $role->givePermissionTo($recovery);
        }

        // Permissions given to a user directly, not through a role.
        $table = config('permission.table_names.model_has_permissions');

        foreach (DB::table($table)->where('permission_id', $sales->id)->get() as $grant) {
            DB::table($table)->insertOrIgnore([...(array) $grant, 'permission_id' => $recovery->id]);
        }

        // A branch's own settings for a role replace its defaults.
        BranchRolePermission::query()->get()
            ->filter(fn (BranchRolePermission $list): bool => in_array('reports.sales', $list->permissions, true))
            ->each(fn (BranchRolePermission $list) => $list->update([
                'permissions' => array_values(array_unique([...$list->permissions, 'reports.recovery'])),
            ]));

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        BranchRolePermission::query()->get()->each(fn (BranchRolePermission $list) => $list->update([
            'permissions' => array_values(array_diff($list->permissions, ['reports.recovery'])),
        ]));

        Permission::query()->where('name', 'reports.recovery')->get()->each->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
