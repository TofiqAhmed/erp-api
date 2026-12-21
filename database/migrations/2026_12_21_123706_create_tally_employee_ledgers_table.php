<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which Tally ledgers (loan, end of service, salary payable) belong to which
 * HR employee. A row with no employee is a ledger someone unlinked on
 * purpose, so the name matching never links it again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tally_employee_ledgers', function (Blueprint $table) {
            $table->id();
            $table->string('tally_guid')->unique();
            $table->foreignId('employee_id')->nullable()->constrained('hr_employees')->cascadeOnDelete();
            $table->boolean('linked_by_hand')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tally_employee_ledgers');
    }
};
