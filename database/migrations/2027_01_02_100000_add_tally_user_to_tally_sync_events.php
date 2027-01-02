<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lines that tell which Tally user's work the agent brought, next to the agent's own.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tally_sync_events', function (Blueprint $table) {
            // Null on the agent's own lines. In capitals: Tally takes "fasal" and "FASAL" as one user.
            $table->string('tally_user')->nullable()->after('message');
            // What the line is about: 'voucher' or a kind of master, and the GUIDs of those records.
            $table->string('entity', 32)->nullable()->after('tally_user');
            $table->json('guids')->nullable()->after('entity');

            $table->index(['tally_user', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::table('tally_sync_events', function (Blueprint $table) {
            $table->dropIndex(['tally_user', 'occurred_at']);
            $table->dropColumn(['tally_user', 'entity', 'guids']);
        });
    }
};
