<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hr_employees', function (Blueprint $table) {
            $table->string('iqama_number', 30)->nullable()->after('is_saudi');
            $table->string('passport_number', 30)->nullable()->after('iqama_expiry_date');
        });
    }

    public function down(): void
    {
        Schema::table('hr_employees', function (Blueprint $table) {
            $table->dropColumn(['iqama_number', 'passport_number']);
        });
    }
};
