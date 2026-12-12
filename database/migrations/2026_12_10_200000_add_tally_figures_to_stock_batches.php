<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A product's quantity, rate and value as Tally's latest file closes them,
 * kept on its sync batch.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_batches', function (Blueprint $table) {
            $table->decimal('tally_qty', 14, 3)->nullable();
            $table->decimal('tally_rate', 18, 4)->nullable();
            $table->decimal('tally_value', 18, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('stock_batches', function (Blueprint $table) {
            $table->dropColumn(['tally_qty', 'tally_rate', 'tally_value']);
        });
    }
};
