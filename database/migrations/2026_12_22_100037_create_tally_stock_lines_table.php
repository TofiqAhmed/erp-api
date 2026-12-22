<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every stock line of a Tally voucher that stands in its books (not
 * cancelled, deleted or optional), one row per item, so stock in hand and
 * sales by item can be summed without opening each voucher's JSON. Rebuilt
 * from the voucher whenever the agent sends it again or it is found deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tally_stock_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tally_voucher_id')->constrained('tally_vouchers')->cascadeOnDelete();
            $table->string('company_name');
            $table->date('voucher_date');
            $table->string('voucher_type');
            // The Tally type the voucher type is made from: Sales, Credit Note, Purchase, Stock Journal…
            $table->string('base_type');
            $table->string('stock_item');
            $table->string('godown')->nullable();
            // In the item's own unit: inward positive, outward negative. For a
            // physical count, the quantity counted.
            $table->decimal('qty', 20, 4);
            $table->string('unit', 60)->nullable();
            $table->decimal('rate', 20, 4)->nullable();
            $table->decimal('amount', 20, 4)->nullable();
            $table->boolean('is_physical_count')->default(false);

            $table->index(['company_name', 'stock_item', 'voucher_date']);
            // Covers the stock in hand sums, so they never read the table itself.
            $table->index(['company_name', 'is_physical_count', 'voucher_date', 'stock_item', 'qty'], 'tally_stock_lines_balance_index');
            $table->index(['company_name', 'base_type', 'voucher_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tally_stock_lines');
    }
};
