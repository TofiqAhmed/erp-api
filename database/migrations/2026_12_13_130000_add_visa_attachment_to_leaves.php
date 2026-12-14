<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The visa (e.g. exit and re-entry) attached when a leave is approved. Only adds.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hr_leaves', function (Blueprint $table) {
            $table->string('visa_attachment_path')->nullable();
            $table->string('visa_attachment_name')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('hr_leaves', function (Blueprint $table) {
            $table->dropColumn(['visa_attachment_path', 'visa_attachment_name']);
        });
    }
};
