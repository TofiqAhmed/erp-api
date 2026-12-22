<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * A branch's own permission list for a role replaces the role's defaults, and
 * lists saved before the stock-count permissions existed have none of them,
 * so a Branch Manager in such a branch could not open stock counts at all.
 * Each list gets the stock-count permissions its role has by default.
 * Nothing is taken away.
 */
return new class extends Migration
{
    public function up(): void
    {
        $defaults = Role::query()->with('permissions')->get()->mapWithKeys(fn (Role $role): array => [
            $role->id => $role->permissions->pluck('name')->filter(fn (string $name): bool => str_starts_with($name, 'stock-counts.'))->values()->all(),
        ]);

        foreach (DB::table('branch_role_permissions')->get() as $row) {
            $held = json_decode($row->permissions, true) ?? [];
            $all = array_values(array_unique([...$held, ...($defaults[$row->role_id] ?? [])]));

            if (count($all) !== count($held)) {
                DB::table('branch_role_permissions')->where('id', $row->id)->update(['permissions' => json_encode($all)]);
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Left as they are: the permissions may since have been chosen by hand.
    }
};
