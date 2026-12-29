<?php

use App\Modules\Access\Models\BranchRolePermission;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Editing a purchase order while it waits for approval has its own permission.
 * Only Super Admin starts with it; other roles get it on the Roles page.
 */
return new class extends Migration
{
    private const NEW = 'purchase-orders.edit-pending';

    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $permission = Permission::findOrCreate(self::NEW, 'web');
        Role::query()->where('name', 'Super Admin')->get()->each(fn (Role $role) => $role->givePermissionTo($permission));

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
