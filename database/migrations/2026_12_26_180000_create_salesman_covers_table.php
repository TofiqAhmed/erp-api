<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who sold to a salesman's customers while the salesman was away. Tally does
 * not record it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('salesman_covers', function (Blueprint $table): void {
            $table->id();
            $table->string('company_name');
            $table->string('salesman');
            $table->string('covered_by');
            $table->date('from_date');
            $table->date('to_date');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_name', 'from_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('salesman_covers');
    }
};
