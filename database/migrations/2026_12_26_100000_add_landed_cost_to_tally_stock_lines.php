<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The share of a purchase's customs, clearing and freight that Tally adds to
 * the line's cost. Filled for vouchers already here by the
 * tally-sync rebuild of stock and sales.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tally_stock_lines', function (Blueprint $table) {
            $table->decimal('landed_cost', 20, 4)->nullable()->after('amount');
        });
    }

    public function down(): void
    {
        Schema::table('tally_stock_lines', function (Blueprint $table) {
            $table->dropColumn('landed_cost');
        });
    }
};
