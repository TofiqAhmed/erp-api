<?php

use App\Modules\Access\Models\BranchRolePermission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * The market divided into zones and their locations: which customers are in
 * each, who sells there, and who covered for whom. Tally records none of it.
 * Only Super Admin starts with the permissions; other roles get them on the
 * Roles page.
 */
return new class extends Migration
{
    private const PERMISSIONS = ['sales-zones.view', 'sales-zones.manage', 'sales-zones.assign'];

    public function up(): void
    {
        Schema::create('sales_zones', function (Blueprint $table): void {
            $table->id();
            $table->string('company_name');
            $table->string('name', 100);
            $table->timestamps();

            $table->unique(['company_name', 'name']);
        });

        Schema::create('sales_areas', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('sales_zone_id')->constrained()->restrictOnDelete();
            $table->string('name', 100);
            $table->timestamps();

            $table->unique(['sales_zone_id', 'name']);
        });

        Schema::create('sales_area_assignments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('sales_area_id')->constrained()->restrictOnDelete();
            $table->string('salesman');
            // Who was away, when the salesman only covers; null for the salesman of the location.
            $table->string('covers_for')->nullable();
            $table->date('from_date');
            $table->date('to_date')->nullable();
            $table->string('notes', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            // Kept for the history: a cancelled one never counted.
            $table->boolean('cancelled')->default(false);
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->index(['sales_area_id', 'from_date']);
        });

        Schema::create('sales_area_customers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('sales_area_id')->constrained()->restrictOnDelete();
            $table->string('tally_guid', 100)->index();
            // Null: ever since the books began.
            $table->date('from_date')->nullable();
            $table->date('to_date')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $permissions = array_map(fn (string $name) => Permission::findOrCreate($name, 'web'), self::PERMISSIONS);
        Role::query()->where('name', 'Super Admin')->get()->each(fn (Role $role) => $role->givePermissionTo($permissions));
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        BranchRolePermission::query()->get()->each(fn (BranchRolePermission $list) => $list->update([
            'permissions' => array_values(array_diff($list->permissions, self::PERMISSIONS)),
        ]));
        Permission::query()->whereIn('name', self::PERMISSIONS)->get()->each->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Schema::dropIfExists('sales_area_customers');
        Schema::dropIfExists('sales_area_assignments');
        Schema::dropIfExists('sales_areas');
        Schema::dropIfExists('sales_zones');
    }
};
