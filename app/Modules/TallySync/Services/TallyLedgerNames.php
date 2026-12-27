<?php

namespace App\Modules\TallySync\Services;

use Illuminate\Support\Facades\DB;

/**
 * Ledgers renamed in Tally: their postings, vouchers and sales follow. A
 * voucher's payload stays as it was sent, so whoever reads a ledger's name
 * from one looks it up in current().
 */
class TallyLedgerNames extends TallyMasterNames
{
    protected const ENTITY = 'ledger';

    protected const TABLE = 'tally_ledger_names';

    protected function moveOne(string $companyName, string $old, string $new): void
    {
        foreach (['tally_ledger_postings' => 'ledger_name', 'tally_vouchers' => 'party_ledger', 'tally_sales' => 'party_ledger'] as $table => $column) {
            DB::table($table)->where('company_name', $companyName)->where($column, $old)->update([$column => $new]);
        }
    }
}
