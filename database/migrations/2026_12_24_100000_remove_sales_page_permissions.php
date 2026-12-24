<?php

use App\Modules\Access\Models\BranchRolePermission;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * The Sales page is gone: sales are entered in Tally and read in the Sales
 * report, which has its own permission (reports.sales). Its permissions go
 * from every role and from each branch's own lists.
 */
return new class extends Migration
{
    private const PERMISSIONS = ['sales.view', 'sales.import', 'inventory.delete-sales'];

    /** Who held them by default, for down(). */
    private const VIEWERS = [
        'Super Admin', 'Regional Director', 'Sales Invoicing Officer', 'Cash Officer', 'Accountant', 'Executive Accountant',
    ];

    public function up(): void
    {
        BranchRolePermission::query()->get()->each(function (BranchRolePermission $list): void {
            $kept = array_values(array_diff($list->permissions, self::PERMISSIONS));

            if (count($kept) !== count($list->permissions)) {
                $list->update(['permissions' => $kept]);
            }
        });

        Permission::query()->whereIn('name', self::PERMISSIONS)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * Brings the permissions back to the roles that had them by default.
     * Branch lists are left alone: what each one held is not known any more.
     */
    public function down(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (self::PERMISSIONS as $name) {
            Permission::findOrCreate($name, 'web');
        }

        Role::query()->whereIn('name', self::VIEWERS)->get()->each(fn (Role $role) => $role->givePermissionTo('sales.view'));
        Role::query()->whereIn('name', ['Super Admin', 'Sales Invoicing Officer'])->get()->each(fn (Role $role) => $role->givePermissionTo('sales.import'));
        Role::query()->where('name', 'Super Admin')->get()->each(fn (Role $role) => $role->givePermissionTo('inventory.delete-sales'));
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
