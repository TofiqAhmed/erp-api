<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Leave requests with approval, paid and unpaid days, opening balances and
 * per-designation rules. Only adds: leave already recorded stays approved and
 * fully paid.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hr_leaves', function (Blueprint $table) {
            $table->string('type', 20)->default('annual');
            $table->string('status', 20)->default('approved')->index();
            $table->unsignedInteger('paid_days')->default(0);
            $table->unsignedInteger('unpaid_days')->default(0);
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 500)->nullable();
            $table->string('attachment_path')->nullable();
            $table->string('attachment_name')->nullable();
        });
        DB::table('hr_leaves')->update(['paid_days' => DB::raw('days')]);

        Schema::table('hr_employees', function (Blueprint $table) {
            // The paid days an employee had on a date, entered by hand.
            $table->integer('leave_opening_balance')->nullable();
            $table->date('leave_opening_date')->nullable();
        });

        Schema::table('hr_settings', function (Blueprint $table) {
            $table->unsignedInteger('total_leave_days')->default(30);
            $table->unsignedInteger('max_carry_forward')->nullable();
            $table->string('leave_allotment', 20)->default('after_year');
            $table->boolean('deduct_unpaid_leave')->default(true);
        });

        Schema::create('hr_leave_policies', function (Blueprint $table) {
            $table->id();
            $table->string('scope', 20);
            $table->string('value');
            $table->unsignedInteger('paid_days');
            $table->timestamps();
            $table->unique(['scope', 'value']);
        });

        // Added here rather than by re-running the seeder, which would reset
        // permissions that were customised on the Roles page.
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $permission = Permission::findOrCreate('hr.approve-leave', 'web');
        Role::query()->whereIn('name', ['Super Admin', 'CEO', 'Human Resource'])->get()
            ->each(fn (Role $role) => $role->givePermissionTo($permission));
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_leave_policies');
        Schema::table('hr_settings', function (Blueprint $table) {
            $table->dropColumn(['total_leave_days', 'max_carry_forward', 'leave_allotment', 'deduct_unpaid_leave']);
        });
        Schema::table('hr_employees', function (Blueprint $table) {
            $table->dropColumn(['leave_opening_balance', 'leave_opening_date']);
        });
        Schema::table('hr_leaves', function (Blueprint $table) {
            $table->dropConstrainedForeignId('decided_by');
            $table->dropIndex(['status']);
            $table->dropColumn(['type', 'status', 'paid_days', 'unpaid_days', 'decided_at', 'decision_note', 'attachment_path', 'attachment_name']);
        });
    }
};
