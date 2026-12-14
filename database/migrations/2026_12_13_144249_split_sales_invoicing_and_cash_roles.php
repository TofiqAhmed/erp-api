<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * "Sales Invoicing & Cash Officer" becomes two roles. The old one is renamed,
 * so the people holding it become Sales Invoicing Officers.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (['sales.view', 'sales.import', 'shipments.view', 'reports.view', 'purchase-orders.view'] as $name) {
            Permission::findOrCreate($name, 'web');
        }

        $invoicing = Role::query()->where('name', 'Sales Invoicing & Cash Officer')->first();

        // Nothing to split on a new install: the seeder creates both.
        if ($invoicing === null) {
            return;
        }

        $invoicing->update(['name' => 'Sales Invoicing Officer']);
        // Only what moves is taken away; anything else given to the role stays.
        $invoicing->revokePermissionTo('purchase-orders.view');

        Role::findOrCreate('Cash Officer', 'web')->givePermissionTo('sales.view', 'purchase-orders.view', 'reports.view');
    }

    public function down(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $invoicing = Role::query()->where('name', 'Sales Invoicing Officer')->first();
        $invoicing?->update(['name' => 'Sales Invoicing & Cash Officer']);
        $invoicing?->givePermissionTo('purchase-orders.view');
        Role::query()->where('name', 'Cash Officer')->whereDoesntHave('users')->delete();
    }
};
