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
        // Documents uploaded before categories existed land in OTHER.
        Schema::table('purchase_order_documents', function (Blueprint $table) {
            $table->string('category', 20)->default('OTHER')->after('purchase_order_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('purchase_order_documents', function (Blueprint $table) {
            $table->dropColumn('category');
        });
    }
};
