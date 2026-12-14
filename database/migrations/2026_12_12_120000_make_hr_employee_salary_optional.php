<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Payroll and salary were removed from HR. Existing salary data is kept; the
 * column just no longer has to be filled in for new employees.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hr_employees', function (Blueprint $table): void {
            $table->decimal('basic_salary', 12, 2)->default(0)->change();
        });
    }

    public function down(): void
    {
        Schema::table('hr_employees', function (Blueprint $table): void {
            $table->decimal('basic_salary', 12, 2)->change();
        });
    }
};
