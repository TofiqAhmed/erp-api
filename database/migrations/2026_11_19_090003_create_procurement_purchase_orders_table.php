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
        Schema::create('purchase_orders', function (Blueprint $table) {
            $table->id();
            $table->string('po_number', 40)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('supplier_id')->constrained('suppliers')->restrictOnDelete();
            $table->date('order_date');
            $table->foreignId('currency_id')->constrained('currencies')->restrictOnDelete();
            $table->decimal('exchange_rate_to_sar', 12, 6)->default(1);
            $table->decimal('war_surcharge_amount', 18, 2)->default(0);
            $table->decimal('pi_amount', 18, 2)->default(0);
            $table->decimal('total_sar_amount', 18, 2)->default(0);
            $table->enum('payment_type', ['CASH', 'CREDIT']);
            $table->enum('status', [
                'DRAFT', 'PENDING_APPROVAL', 'APPROVED', 'REJECTED',
                'SHIPPED', 'PARTIALLY_SHIPPED', 'COMPLETED', 'CANCELLED',
            ])->default('DRAFT');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('purchase_orders');
    }
};
