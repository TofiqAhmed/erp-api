<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tally_sync_states', function (Blueprint $table) {
            // What the agent says about itself on each heartbeat (queue, Tally health, progress).
            $table->json('details')->nullable()->after('last_error');
        });

        Schema::create('tally_sync_events', function (Blueprint $table) {
            $table->id();
            $table->string('company_name');
            $table->string('level', 10);
            $table->string('message', 500);
            $table->timestamp('occurred_at');
            $table->timestamp('created_at')->nullable();

            $table->index(['company_name', 'id']);
            $table->index('occurred_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tally_sync_events');

        Schema::table('tally_sync_states', function (Blueprint $table) {
            $table->dropColumn('details');
        });
    }
};
