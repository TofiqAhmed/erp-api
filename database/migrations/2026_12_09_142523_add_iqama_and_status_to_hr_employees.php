<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('hr_employees', function (Blueprint $table) {
            $table->date('iqama_expiry_date')->nullable()->after('is_saudi');
            // active | on_leave | resigned
            $table->string('status', 20)->default('active')->after('end_date')->index();
        });

        // Someone whose last day has already passed has left.
        DB::table('hr_employees')
            ->whereNotNull('end_date')
            ->whereDate('end_date', '<=', today())
            ->update(['status' => 'resigned']);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('hr_employees', function (Blueprint $table) {
            $table->dropIndex(['status']);
            $table->dropColumn(['iqama_expiry_date', 'status']);
        });
    }
};
