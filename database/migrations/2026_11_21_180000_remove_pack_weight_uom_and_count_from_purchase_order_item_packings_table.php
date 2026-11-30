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
            $table->dropConstrainedForeignId('pack_weight_uom_id');
            $table->dropColumn('pack_count');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('purchase_order_item_packings', function (Blueprint $table) {
            $table->foreignId('pack_weight_uom_id')->after('pack_weight_value')
                ->constrained('units_of_measure')->restrictOnDelete();
            $table->unsignedInteger('pack_count')->after('pack_weight_uom_id');
        });
    }
};
