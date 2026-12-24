<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Comparing the ERP with Tally: a request of its own kind, what each side held per day and voucher type, and the
     * vouchers that differ. A request can also name single days, to read again only the days that differed.
     */
    public function up(): void
    {
        Schema::table('tally_sync_requests', function (Blueprint $table): void {
            $table->string('kind', 16)->default('fetch')->after('tally_company');
            // Only these days of the range (null = every day of it).
            $table->json('days')->nullable()->after('to_date');
            // Send every voucher again, also those the agent believes the ERP already has.
            $table->boolean('resend')->default(false)->after('days');
            // The comparison whose differences this request puts right.
            $table->foreignId('fixes_request_id')->nullable()->after('resend')->constrained('tally_sync_requests')->nullOnDelete();
        });

        Schema::create('tally_compare_days', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tally_sync_request_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->string('voucher_type');
            $table->unsignedInteger('tally_count')->default(0);
            $table->decimal('tally_amount', 20, 4)->default(0);
            $table->unsignedInteger('erp_count')->default(0);
            $table->decimal('erp_amount', 20, 4)->default(0);

            $table->index(['tally_sync_request_id', 'date']);
        });

        Schema::create('tally_compare_vouchers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tally_sync_request_id')->constrained()->cascadeOnDelete();
            $table->string('status', 16);
            // The day it counts under: Tally's date, or the ERP's where Tally does not list it.
            $table->date('date');
            $table->string('guid');
            $table->string('voucher_type');
            $table->string('voucher_number')->nullable();
            $table->string('party_ledger')->nullable();
            $table->date('tally_date')->nullable();
            $table->date('erp_date')->nullable();
            $table->decimal('tally_amount', 20, 4)->nullable();
            $table->decimal('erp_amount', 20, 4)->nullable();
            $table->unsignedBigInteger('erp_voucher_id')->nullable();

            $table->unique(['tally_sync_request_id', 'guid']);
            $table->index(['tally_sync_request_id', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tally_compare_vouchers');
        Schema::dropIfExists('tally_compare_days');
        Schema::table('tally_sync_requests', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('fixes_request_id');
            $table->dropColumn(['kind', 'days', 'resend']);
        });
    }
};
