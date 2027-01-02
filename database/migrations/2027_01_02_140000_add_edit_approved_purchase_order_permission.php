<?php

use App\Modules\Access\Models\BranchRolePermission;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Editing a purchase order after its approval has its own permission. The roles
 * that could do so until now keep it; others get it on the Roles page.
 */
return new class extends Migration
{
    private const NEW = 'purchase-orders.edit-approved';

    private const ROLES = ['Super Admin', 'CEO', 'Branch Manager'];

    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $permission = Permission::findOrCreate(self::NEW, 'web');
        $roles = Role::query()->whereIn('name', self::ROLES)->get();
        $roles->each(fn (Role $role) => $role->givePermissionTo($permission));

        // A branch's own list replaces the role's, so it needs the permission too.
        BranchRolePermission::query()->whereIn('role_id', $roles->pluck('id'))->get()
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
