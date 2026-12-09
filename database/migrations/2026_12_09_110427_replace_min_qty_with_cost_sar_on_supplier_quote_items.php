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
        Schema::table('supplier_quote_items', function (Blueprint $table) {
            $table->dropColumn('min_qty');
            $table->decimal('cost_sar', 18, 4)->nullable()->after('price_basis');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('supplier_quote_items', function (Blueprint $table) {
            $table->dropColumn('cost_sar');
            $table->decimal('min_qty', 14, 3)->nullable()->after('price_basis');
        });
    }
};
