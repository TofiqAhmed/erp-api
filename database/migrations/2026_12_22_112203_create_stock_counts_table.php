<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Physical stock counts. A manager opens a count for a date; counters enter
 * what they find, item by item, and the entries are set against the Tally
 * stock in hand at the end of that date. Items that differ can be counted
 * again in a further round before the count is closed, when the result is
 * kept as it stood (stock_count_items) for fixing the stock in Tally.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_counts', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 30)->unique();
            $table->string('title');
            $table->string('company_name');
            $table->foreignId('warehouse_id')->nullable()->constrained('warehouses')->nullOnDelete();
            // Only this product group and the groups under it, or every item.
            $table->foreignId('category_id')->nullable()->constrained('product_categories')->nullOnDelete();
            // The Tally stock is taken at the end of this day.
            $table->date('count_date');
            // counting: entries open; review: entries closed for the manager to
            // decide; closed: the result is kept; cancelled.
            $table->string('status', 20)->default('counting');
            $table->unsignedSmallInteger('round')->default(1);
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->constrained('users');
            $table->foreignId('closed_by')->nullable()->constrained('users');
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->index(['company_name', 'status']);
        });

        Schema::create('stock_count_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_count_id')->constrained()->cascadeOnDelete();
            $table->string('stock_item');
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            // The round the item is to be counted again in, if a recount was asked for.
            $table->unsignedSmallInteger('recount_round')->nullable();
            // Kept when the count closes.
            $table->decimal('system_qty', 20, 4)->nullable();
            $table->decimal('counted_qty', 20, 4)->nullable();
            $table->decimal('difference', 20, 4)->nullable();
            $table->decimal('unit_cost', 20, 4)->nullable();
            $table->string('unit', 60)->nullable();
            $table->timestamps();

            $table->unique(['stock_count_id', 'stock_item']);
        });

        Schema::create('stock_count_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_count_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('round');
            $table->string('stock_item');
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->decimal('qty', 20, 4);
            $table->string('unit', 60)->nullable();
            // Where in the warehouse, or anything the counter wants to add.
            $table->string('note')->nullable();
            $table->foreignId('counted_by')->constrained('users');
            $table->timestamps();

            $table->index(['stock_count_id', 'round', 'stock_item']);
            $table->index(['stock_count_id', 'counted_by']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_count_entries');
        Schema::dropIfExists('stock_count_items');
        Schema::dropIfExists('stock_counts');
    }
};
