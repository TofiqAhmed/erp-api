<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Tally Sync page counts, filters and sorts a company's vouchers. Every
 * voucher row carries its full Tally payload, so each of those has to be
 * answered from an index: reading the rows themselves takes seconds.
 *
 * The company comes last on purpose. Nearly every row is the same company's,
 * and an index starting with it gets picked for queries it cannot answer
 * alone, which is slower than having no index.
 */
return new class extends Migration
{
    private const INDEXES = [
        ['voucher_type', 'company_name'],
        ['deleted_in_tally', 'is_cancelled', 'voucher_date', 'company_name'],
        ['voucher_number', 'company_name'],
        ['party_ledger', 'company_name'],
        ['amount', 'company_name'],
    ];

    public function up(): void
    {
        Schema::table('tally_vouchers', function (Blueprint $table) {
            foreach (self::INDEXES as $position => $columns) {
                $table->index($columns, 'tally_vouchers_list_'.($position + 1));
            }
        });
    }

    public function down(): void
    {
        Schema::table('tally_vouchers', function (Blueprint $table) {
            foreach (array_keys(self::INDEXES) as $position) {
                $table->dropIndex('tally_vouchers_list_'.($position + 1));
            }
        });
    }
};
