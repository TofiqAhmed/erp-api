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
            // Same pattern as direct_cost: suggested from direct_cost *
            // (1 + markup_percent / 100) by default, but a real, editable,
            // stored value — not purely derived — since the real selling
            // price is sometimes decided manually.
            $table->decimal('selling_price', 18, 4)->nullable()->after('markup_percent');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('purchase_order_items', function (Blueprint $table) {
            $table->dropColumn('selling_price');
        });
    }
};
