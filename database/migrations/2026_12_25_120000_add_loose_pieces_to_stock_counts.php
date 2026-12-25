<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Loose pieces in a stock count: an opened carton is counted as the pieces
 * left in it. Tally does not say how many pieces most cartons hold, so a
 * manager confirms it on the product.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            // Pieces in one full unit. Only ever a confirmed figure.
            $table->unsignedInteger('pcs_per_unit')->nullable();
            $table->foreignId('pcs_per_unit_confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('pcs_per_unit_confirmed_at')->nullable();
        });

        Schema::table('stock_count_entries', function (Blueprint $table) {
            // Pieces found in opened units, on top of the full units in qty.
            $table->unsignedInteger('pcs')->nullable();
        });

        Schema::table('stock_count_items', function (Blueprint $table) {
            // Kept when the count closes.
            $table->unsignedInteger('pcs_per_unit')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('stock_count_items', fn (Blueprint $table) => $table->dropColumn('pcs_per_unit'));
        Schema::table('stock_count_entries', fn (Blueprint $table) => $table->dropColumn('pcs'));
        Schema::table('products', function (Blueprint $table) {
            $table->dropConstrainedForeignId('pcs_per_unit_confirmed_by');
            $table->dropColumn(['pcs_per_unit', 'pcs_per_unit_confirmed_at']);
        });
    }
};
