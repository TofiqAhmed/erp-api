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
        Schema::table('shipment_items', function (Blueprint $table) {
            // Freight is entered per item, in SAR. actual_cost and
            // selling_price are then suggested from the linked purchase
            // order item's direct_cost/markup_percent plus this freight —
            // same "suggested but editable, stored" pattern as the purchase
            // order item's own direct_cost/selling_price.
            $table->decimal('freight_amount', 18, 4)->nullable()->after('qty');
            $table->decimal('actual_cost', 18, 4)->nullable()->after('freight_amount');
            $table->decimal('selling_price', 18, 4)->nullable()->after('actual_cost');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('shipment_items', function (Blueprint $table) {
            $table->dropColumn(['freight_amount', 'actual_cost', 'selling_price']);
        });
    }
};
