<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hr_employees', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches');
            $table->foreignId('user_id')->nullable()->unique()->constrained('users')->nullOnDelete();
            $table->string('employee_code')->unique();
            $table->string('name');
            $table->string('email')->nullable()->unique();
            $table->string('job_title')->nullable();
            $table->boolean('is_saudi')->default(false);
            $table->date('joining_date');
            $table->date('end_date')->nullable();
            $table->decimal('basic_salary', 12, 2);
            $table->decimal('housing_allowance', 12, 2)->default(0);
            $table->decimal('transport_allowance', 12, 2)->default(0);
            $table->decimal('other_allowance', 12, 2)->default(0);
            // What was already used before records started being kept here.
            $table->unsignedInteger('leave_taken_before')->default(0);
            $table->unsignedInteger('tickets_used_before')->default(0);
            $table->timestamps();
        });

        Schema::create('hr_salary_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('hr_employees')->cascadeOnDelete();
            $table->string('type', 20);
            $table->decimal('amount', 12, 2);
            $table->decimal('previous_basic_salary', 12, 2)->nullable();
            $table->date('effective_date');
            $table->string('note', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('hr_leaves', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('hr_employees')->cascadeOnDelete();
            $table->date('start_date');
            $table->date('end_date');
            $table->unsignedInteger('days');
            $table->string('note', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('hr_air_tickets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('hr_employees')->cascadeOnDelete();
            $table->date('issued_date');
            $table->string('destination')->nullable();
            $table->decimal('amount', 12, 2)->nullable();
            $table->string('note', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('hr_settings', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('leave_days');
            $table->unsignedInteger('senior_leave_days');
            $table->unsignedInteger('senior_after_years');
            $table->unsignedInteger('ticket_every_years');
            $table->timestamps();
        });

        // Added here rather than by re-running the seeder, which would reset
        // permissions that were customised on the Roles page.
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $permissions = [Permission::findOrCreate('hr.view', 'web'), Permission::findOrCreate('hr.manage', 'web')];
        Role::findOrCreate('Human Resource', 'web')->givePermissionTo($permissions);
        Role::query()->whereIn('name', ['Super Admin', 'CEO'])->get()
            ->each(fn (Role $role) => $role->givePermissionTo($permissions));
    }

    public function down(): void
    {
        foreach (['hr_settings', 'hr_air_tickets', 'hr_leaves', 'hr_salary_adjustments', 'hr_employees'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
