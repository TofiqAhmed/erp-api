<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * Only Super Admin to begin with; it can be given to other roles on the
     * Roles page.
     */
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $permission = Permission::findOrCreate('inventory.delete-sales', 'web');
        Role::query()->where('name', 'Super Admin')->get()
            ->each(fn (Role $role) => $role->givePermissionTo($permission));
    }

    public function down(): void
    {
        Permission::query()->where('name', 'inventory.delete-sales')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
