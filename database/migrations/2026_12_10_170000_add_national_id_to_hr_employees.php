<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hr_employees', function (Blueprint $table) {
            $table->string('national_id_number', 30)->nullable()->after('is_saudi');
            $table->date('national_id_expiry_date')->nullable()->after('national_id_number');
        });
    }

    public function down(): void
    {
        Schema::table('hr_employees', function (Blueprint $table) {
            $table->dropColumn(['national_id_number', 'national_id_expiry_date']);
        });
    }
};
