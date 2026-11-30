<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Tally's free-text units (e.g. "CART") don't all map to an existing
        // units_of_measure row, so a stock-summary-sync receipt often has no
        // clean uom_id. Rebuilt via drop+recreate rather than a column
        // ->change(), since doctrine/dbal isn't installed (see the matching
        // products.default_uom_id migration for the same reasoning).
        Schema::table('stock_receipts', function (Blueprint $table) {
            $table->dropForeign(['uom_id']);
            $table->dropColumn('uom_id');
        });

        Schema::table('stock_receipts', function (Blueprint $table) {
            $table->foreignId('uom_id')->nullable()->after('gross_qty')
                ->constrained('units_of_measure')->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('stock_receipts', function (Blueprint $table) {
            $table->dropForeign(['uom_id']);
            $table->dropColumn('uom_id');
        });

        Schema::table('stock_receipts', function (Blueprint $table) {
            $table->foreignId('uom_id')->after('gross_qty')
                ->constrained('units_of_measure')->restrictOnDelete();
        });
    }
};
