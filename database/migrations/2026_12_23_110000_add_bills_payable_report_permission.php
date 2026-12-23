<?php

use App\Modules\Access\Models\BranchRolePermission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * The bills payable report has its own permission, given to whoever already
 * has both the supplier report and the supplier list, which shows balances.
 * Nothing is taken away.
 */
return new class extends Migration
{
    private const NEEDED = ['reports.suppliers', 'suppliers.view'];

    private const NEW = 'reports.bills-payable';

    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $needed = array_map(fn (string $name): Permission => Permission::findOrCreate($name, 'web'), self::NEEDED);
        $new = Permission::findOrCreate(self::NEW, 'web');

        foreach (Role::query()->with('permissions')->get() as $role) {
            if ($role->permissions->whereIn('name', self::NEEDED)->count() === count(self::NEEDED)) {
                $role->givePermissionTo($new);
            }
        }

        // Permissions given to a user directly, not through a role.
        $table = config('permission.table_names.model_has_permissions');
        $second = DB::table($table)->where('permission_id', $needed[1]->id)->get()
            ->map(fn (object $grant): string => json_encode([...(array) $grant, 'permission_id' => null]))->all();

        foreach (DB::table($table)->where('permission_id', $needed[0]->id)->get() as $grant) {
            if (in_array(json_encode([...(array) $grant, 'permission_id' => null]), $second, true)) {
                DB::table($table)->insertOrIgnore([...(array) $grant, 'permission_id' => $new->id]);
            }
        }

        // A branch's own settings for a role replace its defaults.
        BranchRolePermission::query()->get()
            ->filter(fn (BranchRolePermission $list): bool => array_diff(self::NEEDED, $list->permissions) === [])
            ->each(fn (BranchRolePermission $list) => $list->update([
                'permissions' => array_values(array_unique([...$list->permissions, self::NEW])),
            ]));

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        BranchRolePermission::query()->get()->each(fn (BranchRolePermission $list) => $list->update([
            'permissions' => array_values(array_diff($list->permissions, [self::NEW])),
        ]));

        Permission::query()->where('name', self::NEW)->get()->each->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
