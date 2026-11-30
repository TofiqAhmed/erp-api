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
        Schema::table('purchase_order_items', function (Blueprint $table) {
            // Suggested from price/weight/exchange rate by default, but
            // editable — a bag's real landed cost is sometimes decided
            // manually rather than by the formula alone.
            $table->decimal('direct_cost', 18, 4)->nullable()->after('line_amount');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('purchase_order_items', function (Blueprint $table) {
            $table->dropColumn('direct_cost');
        });
    }
};
