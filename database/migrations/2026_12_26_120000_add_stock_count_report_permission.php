<?php

use App\Modules\Access\Models\BranchRolePermission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * The stock count report has its own permission, given to whoever already sees
 * the results of a stock count. Nothing is taken away.
 */
return new class extends Migration
{
    private const ANY_OF = ['stock-counts.view', 'stock-counts.manage'];

    private const NEW = 'reports.stock-count';

    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $old = array_map(fn (string $name): int => Permission::findOrCreate($name, 'web')->id, self::ANY_OF);
        $new = Permission::findOrCreate(self::NEW, 'web');

        Role::query()->with('permissions')->get()
            ->filter(fn (Role $role): bool => $role->permissions->whereIn('name', self::ANY_OF)->isNotEmpty())
            ->each(fn (Role $role) => $role->givePermissionTo($new));

        // Permissions given to a user directly, not through a role.
        $table = config('permission.table_names.model_has_permissions');

        foreach (DB::table($table)->whereIn('permission_id', $old)->get() as $grant) {
            DB::table($table)->insertOrIgnore([...(array) $grant, 'permission_id' => $new->id]);
        }

        // A branch's own settings for a role replace its defaults.
        BranchRolePermission::query()->get()
            ->filter(fn (BranchRolePermission $list): bool => array_intersect(self::ANY_OF, $list->permissions) !== [])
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
