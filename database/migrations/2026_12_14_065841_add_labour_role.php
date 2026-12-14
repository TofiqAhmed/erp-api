<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Role;

return new class extends Migration
{
    /**
     * Labour starts with no permissions; a Super Admin can tick them on the
     * Roles & Permissions page.
     */
    public function up(): void
    {
        Role::findOrCreate('Labour', 'web');
    }

    public function down(): void
    {
        Role::query()->where('name', 'Labour')->whereDoesntHave('users')->delete();
    }
};
