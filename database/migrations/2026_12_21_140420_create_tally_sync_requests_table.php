<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Date ranges an admin asked the on-site agent to read from Tally, and how far it got.
     */
    public function up(): void
    {
        Schema::create('tally_sync_requests', function (Blueprint $table): void {
            $table->id();
            $table->string('company_name');
            // The Tally company to read: this agent's own, or another one open in Tally (an older year's books).
            $table->string('tally_company');
            $table->date('from_date');
            $table->date('to_date');
            $table->string('run_at', 16)->default('now');
            $table->string('status', 16)->default('pending');
            $table->unsignedInteger('days_total');
            $table->unsignedInteger('days_done')->default(0);
            $table->unsignedInteger('vouchers_read')->default(0);
            $table->string('message', 500)->nullable();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['company_name', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tally_sync_requests');
    }
};
