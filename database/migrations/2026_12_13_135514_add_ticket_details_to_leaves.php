<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hr_leaves', function (Blueprint $table) {
            $table->date('ticket_issued_date')->nullable()->after('ticket_type');
            $table->string('ticket_destination')->nullable()->after('ticket_issued_date');
            $table->decimal('ticket_amount', 12, 2)->nullable()->after('ticket_destination');
            $table->string('ticket_note', 500)->nullable()->after('ticket_amount');
        });
    }

    public function down(): void
    {
        Schema::table('hr_leaves', function (Blueprint $table) {
            $table->dropColumn(['ticket_issued_date', 'ticket_destination', 'ticket_amount', 'ticket_note']);
        });
    }
};
