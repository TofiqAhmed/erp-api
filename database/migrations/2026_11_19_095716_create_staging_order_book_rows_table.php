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
        Schema::create('staging_order_book_rows', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('excel_row_number');
            $table->string('sr_raw')->nullable();
            $table->string('order_date_raw')->nullable();
            $table->string('sord_cont_no_raw')->nullable();
            $table->string('supplier_raw')->nullable();
            $table->string('ind_raw')->nullable();
            $table->string('qty_raw')->nullable();
            $table->string('item_type_raw')->nullable();
            $table->string('per_mton_raw')->nullable();
            $table->string('war_surcharge_raw')->nullable();
            $table->string('currency_raw')->nullable();
            $table->string('pi_amount_raw')->nullable();
            $table->string('after_war_risk_raw')->nullable();
            $table->string('sar_amount_raw')->nullable();
            $table->string('type_raw')->nullable();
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
        Schema::dropIfExists('staging_order_book_rows');
    }
};
