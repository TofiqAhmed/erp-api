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
            $table->dropColumn(['freight_amount', 'actual_cost', 'selling_price']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('shipment_items', function (Blueprint $table) {
            $table->decimal('freight_amount', 18, 4)->nullable()->after('qty');
            $table->decimal('actual_cost', 18, 4)->nullable()->after('freight_amount');
            $table->decimal('selling_price', 18, 4)->nullable()->after('actual_cost');
        });
    }
};
