<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * The Tally PC stays signed in to the ERP, so it gets a role of its own that
 * opens the Tally Sync page and nothing else, in place of a Super Admin login.
 */
return new class extends Migration
{
    private const PERMISSION = 'tally-sync.access';

    private const ROLE = 'Tally Agent';

    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $permission = Permission::findOrCreate(self::PERMISSION, 'web');
        Role::findOrCreate(self::ROLE, 'web')->givePermissionTo($permission);
        Role::query()->where('name', 'Super Admin')->get()->each(fn (Role $role) => $role->givePermissionTo($permission));

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Role::query()->where('name', self::ROLE)->get()->each->delete();
        Permission::query()->where('name', self::PERMISSION)->get()->each->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
