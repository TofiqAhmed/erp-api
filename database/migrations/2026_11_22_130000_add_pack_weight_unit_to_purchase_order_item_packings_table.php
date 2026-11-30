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
        Schema::table('purchase_order_item_packings', function (Blueprint $table) {
            $table->enum('pack_weight_unit', ['KG', 'PCS'])->default('KG')->after('pack_weight_value');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('purchase_order_item_packings', function (Blueprint $table) {
            $table->dropColumn('pack_weight_unit');
        });
    }
};
