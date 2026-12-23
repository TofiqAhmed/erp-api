<?php

namespace App\Modules\TallySync\Services;

use App\Modules\TallySync\Models\TallyLedgerPosting;
use App\Modules\TallySync\Models\TallyMaster;

/**
 * What the company owes on supplier ledgers today: the opening balance and
 * every posting since. Tally's sign is kept, so an amount still to be paid is
 * positive and an advance to the supplier is negative.
 */
class TallyPayables
{
    public function __construct(private readonly TallyVoucherTypes $voucherTypes) {}

    /**
     * @param  list<string>  $ledgerGuids
     * @return array<string, float> balance by ledger GUID, in the books' currency
     */
    public function balances(string $company, array $ledgerGuids): array
    {
        $ledgers = TallyMaster::query()
            ->where('company_name', $company)
            ->where('entity', 'ledger')
            ->whereIn('guid', $ledgerGuids)
            ->get(['guid', 'name', 'opening_balance']);

        if ($ledgers->isEmpty()) {
            return [];
        }

        $posted = TallyLedgerPosting::query()
            // Left to itself MySQL may walk every voucher for a few ledgers.
            ->ignoreIndex('tally_ledger_postings_tally_voucher_id_foreign')
            ->join('tally_vouchers', 'tally_vouchers.id', '=', 'tally_ledger_postings.tally_voucher_id')
            ->where('tally_ledger_postings.company_name', $company)
            ->whereIn('tally_ledger_postings.ledger_name', $ledgers->pluck('name')->all())
            ->whereNotIn('tally_vouchers.voucher_type', $this->voucherTypes->offBooks($company))
            ->where('tally_vouchers.is_cancelled', false)
            ->where('tally_vouchers.deleted_in_tally', false)
            ->where('tally_vouchers.voucher_date', '<=', now()->toDateString())
            ->toBase()
            ->groupBy('tally_ledger_postings.ledger_name')
            ->selectRaw('tally_ledger_postings.ledger_name as ledger_name, sum(tally_ledger_postings.amount) as amount')
            ->get()
            // The database may return a name in another case than the ledger's.
            ->mapWithKeys(fn (object $row): array => [mb_strtoupper($row->ledger_name) => (float) $row->amount]);

        return $ledgers
            ->mapWithKeys(fn (TallyMaster $ledger): array => [
                $ledger->guid => round((float) $ledger->opening_balance + $posted->get(mb_strtoupper($ledger->name), 0.0), 2),
            ])
            ->all();
    }
}
