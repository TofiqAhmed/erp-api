<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // PER_CTN added alongside the existing PER_MT/PER_BAG so an order's
        // top-level unit can also be cartons, not just metric tons or bags.
        // MySQL-only: SQLite (used in tests) has no ALTER COLUMN TYPE, and
        // its enum() is just a CHECK constraint on PER_MT/PER_BAG that no
        // existing test data relies on being loosened.
        if (Schema::getConnection()->getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE purchase_order_items MODIFY price_basis ENUM('PER_MT', 'PER_BAG', 'PER_CTN') NOT NULL");
        }

        Schema::table('purchase_order_items', function (Blueprint $table) {
            // How many of the order-level unit (MT/CTN/BAG) were ordered —
            // distinct from `qty`, which is the item-level pack count.
            $table->decimal('order_qty', 14, 3)->nullable()->after('qty');
            // Extra landed cost (freight, customs, handling) per order unit,
            // on top of price_per_unit, feeding into direct_cost.
            $table->decimal('additional_cost', 18, 4)->nullable()->after('markup_percent');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('purchase_order_items', function (Blueprint $table) {
            $table->dropColumn(['order_qty', 'additional_cost']);
        });

        if (Schema::getConnection()->getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE purchase_order_items MODIFY price_basis ENUM('PER_MT', 'PER_BAG') NOT NULL");
        }
    }
};
