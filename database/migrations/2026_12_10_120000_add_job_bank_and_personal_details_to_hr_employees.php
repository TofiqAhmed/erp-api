<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hr_employees', function (Blueprint $table) {
            $table->string('department', 100)->nullable();
            $table->string('gender', 10)->nullable();
            $table->date('date_of_birth')->nullable();
            $table->string('nationality', 2)->nullable();
            $table->string('contract_type', 20)->nullable();
            $table->date('contract_end_date')->nullable();
            $table->date('probation_end_date')->nullable();
            $table->string('health_card_number', 30)->nullable();
            $table->date('health_card_expiry_date')->nullable();
            $table->string('bank_name', 100)->nullable();
            $table->string('iban', 34)->nullable();
            $table->string('emergency_contact_name', 255)->nullable();
            $table->string('emergency_contact_relation', 50)->nullable();
            $table->string('emergency_contact_phone', 30)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('hr_employees', function (Blueprint $table) {
            $table->dropColumn([
                'department', 'gender', 'date_of_birth', 'nationality', 'contract_type', 'contract_end_date',
                'probation_end_date', 'health_card_number', 'health_card_expiry_date', 'bank_name', 'iban',
                'emergency_contact_name', 'emergency_contact_relation', 'emergency_contact_phone',
            ]);
        });
    }
};
