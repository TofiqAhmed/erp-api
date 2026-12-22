<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Stock counts: who counts (stock-counts.count, the new Inventory Counter
 * role), who runs a count and sees the differences (stock-counts.manage), and
 * who may only look at the results (stock-counts.view, such as accounts).
 * Super Admin gets all three.
 */
return new class extends Migration
{
    private const PERMISSIONS = ['stock-counts.view', 'stock-counts.count', 'stock-counts.manage'];

    /**
     * Roles that exist already and what they get.
     */
    private const GRANTS = [
        'Super Admin' => self::PERMISSIONS,
        'CEO' => ['stock-counts.view', 'stock-counts.manage'],
        'Country Manager' => ['stock-counts.view', 'stock-counts.manage'],
        'Branch Manager' => ['stock-counts.view', 'stock-counts.manage'],
        'Finance Viewer' => ['stock-counts.view'],
    ];

    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (self::PERMISSIONS as $name) {
            Permission::findOrCreate($name, 'web');
        }

        Role::findOrCreate('Inventory Counter', 'web')->givePermissionTo('stock-counts.count');

        foreach (self::GRANTS as $roleName => $permissions) {
            Role::query()->where('name', $roleName)->where('guard_name', 'web')->first()?->givePermissionTo($permissions);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Role::query()->where('name', 'Inventory Counter')->whereDoesntHave('users')->delete();
        Permission::query()->whereIn('name', self::PERMISSIONS)->get()->each->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
