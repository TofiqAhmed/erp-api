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
        Schema::table('products', function (Blueprint $table) {
            $table->string('part_no', 60)->nullable()->unique()->after('sku');
            $table->string('unit', 60)->nullable()->after('category_id');
            $table->string('per_unit', 60)->nullable()->after('unit');
        });

        // default_uom_id is not supplied by the bulk stock-item import, so it
        // needs to become optional. Rebuilt via drop+recreate rather than a
        // column ->change(), since doctrine/dbal isn't installed.
        Schema::table('products', function (Blueprint $table) {
            $table->dropForeign(['default_uom_id']);
            $table->dropColumn('default_uom_id');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->foreignId('default_uom_id')->nullable()->after('part_no')
                ->constrained('units_of_measure')->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropForeign(['default_uom_id']);
            $table->dropColumn('default_uom_id');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->foreignId('default_uom_id')->after('name')
                ->constrained('units_of_measure')->restrictOnDelete();
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['part_no', 'unit', 'per_unit']);
        });
    }
};
