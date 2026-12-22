<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Deleting a stock count removes its entries and result for good, so only
 * Super Admin has it to start with; it can be given to other roles on the
 * Roles & Permissions page.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Permission::findOrCreate('stock-counts.delete', 'web');
        Role::query()->where('name', 'Super Admin')->where('guard_name', 'web')->first()?->givePermissionTo('stock-counts.delete');

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::query()->where('name', 'stock-counts.delete')->get()->each->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
