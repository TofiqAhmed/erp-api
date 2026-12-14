<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The air ticket asked for with a leave. Only adds.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hr_leaves', function (Blueprint $table) {
            $table->string('ticket_type', 10)->nullable();
            $table->string('ticket_attachment_path')->nullable();
            $table->string('ticket_attachment_name')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('hr_leaves', function (Blueprint $table) {
            $table->dropColumn(['ticket_type', 'ticket_attachment_path', 'ticket_attachment_name']);
        });
    }
};
