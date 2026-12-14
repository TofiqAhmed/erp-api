<?php

use App\Modules\Access\Models\BranchRolePermission;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Sales on their own, for someone who should not see inventory. The inventory
 * permissions keep opening the Sales pages as before.
 */
return new class extends Migration
{
    private const PERMISSIONS = ['sales.view', 'sales.import'];

    private const ROLES = ['Super Admin', 'Sales Invoicing & Cash Officer'];

    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (self::PERMISSIONS as $name) {
            Permission::findOrCreate($name, 'web');
        }

        Role::query()->whereIn('name', self::ROLES)->get()->each(function (Role $role): void {
            $role->givePermissionTo(self::PERMISSIONS);

            // A branch with its own list for this role replaces the defaults.
            BranchRolePermission::query()->where('role_id', $role->id)->get()
                ->each(fn (BranchRolePermission $override) => $override->update([
                    'permissions' => array_values(array_unique([...$override->permissions, ...self::PERMISSIONS])),
                ]));
        });
    }

    public function down(): void
    {
        Permission::query()->whereIn('name', self::PERMISSIONS)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
