<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hr_employees', function (Blueprint $table) {
            $table->string('blood_group', 3)->nullable();
            $table->string('driver_id_number', 30)->nullable();
            $table->date('driver_id_expiry_date')->nullable();
            $table->string('driving_license_number', 30)->nullable();
            $table->date('driving_license_expiry_date')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('hr_employees', function (Blueprint $table) {
            $table->dropColumn([
                'blood_group', 'driver_id_number', 'driver_id_expiry_date',
                'driving_license_number', 'driving_license_expiry_date',
            ]);
        });
    }
};
