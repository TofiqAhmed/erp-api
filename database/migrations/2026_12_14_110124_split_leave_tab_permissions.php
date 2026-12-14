<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * One permission for each thing on the Leaves page: its Requests, Balances and
 * Rules tabs. Approvers saw all three tabs, so they keep them.
 */
return new class extends Migration
{
    private const REPLACEMENTS = [
        'leaves.view' => ['leaves.view-requests', 'leaves.view-balances', 'leaves.view-rules'],
        'leaves.manage' => ['leaves.record-leave', 'leaves.edit-balances', 'leaves.edit-rules'],
        'leaves.approve' => ['leaves.view-requests', 'leaves.view-balances', 'leaves.view-rules'],
    ];

    public function up(): void
    {
        foreach (array_unique(array_merge(...array_values(self::REPLACEMENTS))) as $name) {
            Permission::findOrCreate($name, 'web');
        }

        foreach (Role::query()->with('permissions')->get() as $role) {
            $role->givePermissionTo($this->replacementsFor($role->permissions->pluck('name')->all()));
        }

        $this->copyDirectGrants();

        // A branch's own settings for a role replace its defaults.
        foreach (DB::table('branch_role_permissions')->get() as $row) {
            $held = json_decode($row->permissions, true) ?? [];
            $all = array_values(array_unique([...$held, ...$this->replacementsFor($held)]));

            DB::table('branch_role_permissions')->where('id', $row->id)->update(['permissions' => json_encode($all)]);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::query()->whereIn('name', array_unique(array_merge(...array_values(self::REPLACEMENTS))))->get()->each->delete();
    }

    /**
     * @param  array<int, string>  $held
     * @return array<int, string>
     */
    private function replacementsFor(array $held): array
    {
        return array_values(array_unique(array_merge([], ...array_values(array_intersect_key(self::REPLACEMENTS, array_flip($held))))));
    }

    /**
     * Permissions given to a user directly, not through a role.
     */
    private function copyDirectGrants(): void
    {
        $table = config('permission.table_names.model_has_permissions');
        $ids = Permission::query()->pluck('id', 'name');

        foreach (self::REPLACEMENTS as $old => $new) {
            foreach (DB::table($table)->where('permission_id', $ids[$old] ?? 0)->get() as $grant) {
                foreach ($new as $name) {
                    DB::table($table)->insertOrIgnore([...(array) $grant, 'permission_id' => $ids[$name]]);
                }
            }
        }
    }
};
