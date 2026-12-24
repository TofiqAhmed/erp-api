<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Tally sync report counts the vouchers that first came in on a day.
 * Without this index it reads every voucher's payload to do so.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tally_vouchers', function (Blueprint $table) {
            $table->index(['created_at', 'company_name'], 'tally_vouchers_arrival');
        });
    }

    public function down(): void
    {
        Schema::table('tally_vouchers', function (Blueprint $table) {
            $table->dropIndex('tally_vouchers_arrival');
        });
    }
};
