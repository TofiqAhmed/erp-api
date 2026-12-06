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
        Schema::table('container_items', function (Blueprint $table) {
            // Null until the container is offloaded.
            $table->decimal('qty_offloaded', 14, 3)->nullable()->after('qty');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('container_items', function (Blueprint $table) {
            $table->dropColumn('qty_offloaded');
        });
    }
};
