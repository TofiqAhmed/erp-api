<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Suppliers are Tally ledgers under the supplier groups. Each keeps the GUID
 * of its ledger, the kind of group it sits in (local or overseas) and the
 * country Tally gives it, which is often one the ERP has no country row for.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('suppliers', function (Blueprint $table) {
            $table->string('tally_guid')->nullable()->unique()->after('id');
            $table->string('tally_group', 20)->nullable()->after('name');
            $table->string('country_name')->nullable()->after('country_id');
        });
    }

    public function down(): void
    {
        Schema::table('suppliers', function (Blueprint $table) {
            $table->dropUnique(['tally_guid']);
            $table->dropColumn(['tally_guid', 'tally_group', 'country_name']);
        });
    }
};
