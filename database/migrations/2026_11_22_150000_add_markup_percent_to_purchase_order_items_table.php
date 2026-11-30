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
            // Selling price is derived from direct_cost * (1 + markup_percent / 100)
            // at read time, not stored — it would otherwise drift out of sync
            // whenever direct_cost is edited.
            $table->decimal('markup_percent', 8, 4)->nullable()->after('direct_cost');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('purchase_order_items', function (Blueprint $table) {
            $table->dropColumn('markup_percent');
        });
    }
};
