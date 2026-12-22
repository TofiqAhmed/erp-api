<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per Tally sales invoice or sales return that stands in its books,
 * so sales can be listed and totalled without reading each voucher's JSON.
 * Rebuilt from the voucher whenever the agent sends it again or it is found
 * deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tally_sales', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tally_voucher_id')->unique()->constrained('tally_vouchers')->cascadeOnDelete();
            $table->string('company_name');
            $table->date('voucher_date');
            $table->string('voucher_type');
            // sale or return
            $table->string('kind', 10);
            $table->string('voucher_number')->nullable();
            $table->string('party')->nullable();
            $table->string('party_ledger')->nullable();
            $table->decimal('amount', 20, 4);
            $table->decimal('vat', 20, 4)->nullable();
            $table->unsignedInteger('items')->default(0);

            $table->index(['company_name', 'voucher_date']);
            $table->index(['company_name', 'voucher_type', 'voucher_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tally_sales');
    }
};
