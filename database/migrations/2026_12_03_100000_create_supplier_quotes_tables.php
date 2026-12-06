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
        // One quote = one message/call from a supplier, however many items it
        // priced. Rates arrive over WhatsApp, email, phone and so on; recording
        // each as it comes lets them be compared later by product or supplier.
        Schema::create('supplier_quotes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('supplier_id')->constrained('suppliers')->restrictOnDelete();
            $table->date('quoted_at');
            $table->string('channel', 20);
            $table->string('contact_person')->nullable();
            $table->foreignId('currency_id')->constrained('currencies')->restrictOnDelete();
            // Snapshot at entry, like purchase orders, so comparisons in SAR
            // don't shift when today's rate changes.
            $table->decimal('exchange_rate_to_sar', 12, 6)->default(1);
            $table->string('incoterm', 5)->nullable();
            $table->date('valid_until')->nullable();
            $table->unsignedInteger('payment_days')->nullable();
            $table->unsignedInteger('shipping_days')->nullable();
            $table->string('reference')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->index(['supplier_id', 'quoted_at']);
        });

        Schema::create('supplier_quote_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_quote_id')->constrained('supplier_quotes')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->decimal('price', 18, 4);
            $table->string('price_basis', 10);
            $table->decimal('min_qty', 14, 3)->nullable();
            $table->string('notes')->nullable();
            $table->timestamps();

            $table->index('product_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('supplier_quote_items');
        Schema::dropIfExists('supplier_quotes');
    }
};
