<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every amount a Tally voucher posts to a ledger, one row per line, so a
 * ledger's balance can be summed without opening each voucher's JSON.
 * Rebuilt from the voucher whenever the agent sends it again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tally_ledger_postings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tally_voucher_id')->constrained('tally_vouchers')->cascadeOnDelete();
            $table->string('company_name');
            $table->string('ledger_name');
            // Tally's sign: a debit is negative, a credit positive.
            $table->string('amount_raw', 64);
            $table->decimal('amount', 20, 4);

            $table->index(['company_name', 'ledger_name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tally_ledger_postings');
    }
};
