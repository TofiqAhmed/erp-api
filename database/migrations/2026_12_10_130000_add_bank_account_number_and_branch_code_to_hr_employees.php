<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hr_employees', function (Blueprint $table) {
            $table->string('bank_account_number', 34)->nullable()->after('bank_name');
            $table->string('bank_branch_code', 20)->nullable()->after('iban');
        });
    }

    public function down(): void
    {
        Schema::table('hr_employees', function (Blueprint $table) {
            $table->dropColumn(['bank_account_number', 'bank_branch_code']);
        });
    }
};
