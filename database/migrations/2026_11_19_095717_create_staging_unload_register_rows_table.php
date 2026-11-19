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
        Schema::create('staging_unload_register_rows', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('excel_row_number');
            $table->string('sn_raw')->nullable();
            $table->string('bl_no_raw')->nullable();
            $table->string('supplier_raw')->nullable();
            $table->string('no_of_container_raw')->nullable();
            $table->string('item_raw')->nullable();
            $table->string('packing_raw')->nullable();
            $table->string('fasah_no_raw')->nullable();
            $table->string('qty_raw')->nullable();
            $table->string('off_load_raw')->nullable();
            $table->string('balance_raw')->nullable();
            $table->string('status_raw')->nullable();
            $table->boolean('processed')->default(false);
            $table->text('processing_notes')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('staging_unload_register_rows');
    }
};
