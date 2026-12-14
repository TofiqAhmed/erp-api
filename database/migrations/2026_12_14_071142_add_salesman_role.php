<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

return new class extends Migration
{
    /**
     * A Salesman starts with the product list only; a Super Admin can tick
     * more on the Roles & Permissions page.
     */
    public function up(): void
    {
        Role::findOrCreate('Salesman', 'web')->givePermissionTo(Permission::findOrCreate('products.view', 'web'));
    }

    public function down(): void
    {
        Role::query()->where('name', 'Salesman')->whereDoesntHave('users')->delete();
    }
};
