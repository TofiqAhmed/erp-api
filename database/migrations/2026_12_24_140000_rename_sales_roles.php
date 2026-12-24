<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Sales Executive becomes Sales & Marketing Manager, and Salesman takes the
 * name Sales Executive. Only the names change: each role keeps its users, its
 * permissions and its branch overrides, which all go by its id.
 */
return new class extends Migration
{
    public function up(): void
    {
        // In this order: the first rename frees the name for the second.
        $this->rename(['Sales Executive' => 'Sales & Marketing Manager', 'Salesman' => 'Sales Executive']);
    }

    public function down(): void
    {
        $this->rename(['Sales Executive' => 'Salesman', 'Sales & Marketing Manager' => 'Sales Executive']);
    }

    /**
     * @param  array<string, string>  $names
     */
    private function rename(array $names): void
    {
        DB::transaction(function () use ($names): void {
            foreach ($names as $from => $to) {
                Role::query()->where('name', $from)->where('guard_name', 'web')->update(['name' => $to]);
            }
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
