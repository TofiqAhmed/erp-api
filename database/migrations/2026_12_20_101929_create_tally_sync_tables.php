<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Read-only mirror of the Tally company, fed by the on-site sync agent.
 * Purely additive: it never touches an existing ERP table.
 *
 * Every Tally amount is stored twice — the exact text Tally sent
 * (`*_raw`) and a DECIMAL copy for queries — so a digit can always be
 * checked against the source.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tally_sync_states', function (Blueprint $table) {
            $table->id();
            $table->string('company_name');
            // masters | vouchers
            $table->string('stream', 32);
            $table->unsignedBigInteger('last_alter_id')->default(0);
            $table->timestamp('last_synced_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();

            $table->unique(['company_name', 'stream']);
        });

        Schema::create('tally_sync_batches', function (Blueprint $table) {
            $table->id();
            // Sent by the agent; a batch received twice is applied once.
            $table->uuid('batch_uuid')->unique();
            $table->string('company_name');
            $table->string('entity', 32);
            $table->unsignedInteger('record_count');
            $table->timestamp('received_at');
            $table->timestamps();
        });

        Schema::create('tally_masters', function (Blueprint $table) {
            $table->id();
            $table->string('company_name');
            // ledger | stock_item | stock_group | stock_category | godown | unit
            $table->string('entity', 32);
            $table->string('guid')->unique();
            $table->unsignedBigInteger('alter_id');
            $table->string('name');
            $table->string('parent')->nullable();
            $table->string('opening_balance_raw', 64)->nullable();
            $table->decimal('opening_balance', 20, 4)->nullable();
            $table->json('payload');
            $table->boolean('deleted_in_tally')->default(false);
            $table->timestamp('synced_at');
            $table->timestamps();

            $table->index(['entity', 'name']);
            $table->index('alter_id');
        });

        Schema::create('tally_vouchers', function (Blueprint $table) {
            $table->id();
            $table->string('company_name');
            $table->string('guid')->unique();
            $table->unsignedBigInteger('alter_id');
            $table->string('voucher_type');
            $table->string('voucher_number')->nullable();
            $table->date('voucher_date');
            $table->string('party_ledger')->nullable();
            $table->string('amount_raw', 64)->nullable();
            $table->decimal('amount', 20, 4)->nullable();
            $table->boolean('is_cancelled')->default(false);
            // Ledger and inventory lines exactly as Tally sent them, until
            // the real structure is confirmed against the live company.
            $table->json('payload');
            $table->boolean('deleted_in_tally')->default(false);
            $table->timestamp('synced_at');
            $table->timestamps();

            $table->index(['voucher_type', 'voucher_date']);
            $table->index('voucher_date');
            $table->index('alter_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tally_vouchers');
        Schema::dropIfExists('tally_masters');
        Schema::dropIfExists('tally_sync_batches');
        Schema::dropIfExists('tally_sync_states');
    }
};
