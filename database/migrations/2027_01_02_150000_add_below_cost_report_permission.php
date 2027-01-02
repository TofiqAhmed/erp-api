<?php

use App\Modules\Access\Models\BranchRolePermission;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * The sales report's "Below cost" tab has its own permission, where it used to
 * need the inventory report's. Everyone with the sales report starts with it.
 */
return new class extends Migration
{
    private const NEW = 'reports.below-cost';

    private const WITH = 'reports.sales';

    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $permission = Permission::findOrCreate(self::NEW, 'web');
        Role::query()->where('name', 'Super Admin')
            ->orWhereHas('permissions', fn ($query) => $query->where('name', self::WITH))
            ->get()->each(fn (Role $role) => $role->givePermissionTo($permission));

        // A branch's own list replaces the role's, so it needs the permission too.
        BranchRolePermission::query()->get()
            ->filter(fn (BranchRolePermission $list): bool => in_array(self::WITH, $list->permissions, true))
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
