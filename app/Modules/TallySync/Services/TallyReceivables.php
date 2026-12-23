<?php

namespace App\Modules\TallySync\Services;

use App\Modules\TallySync\Models\TallyLedgerPosting;
use App\Modules\TallySync\Models\TallyMaster;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * What each customer owes at the end of a period, and how it got there: the
 * balance at the start, what was added (bills and other debits) and what was
 * cleared (receipts, returns, discounts and other credits).
 *
 * Tally's sign is turned round: here an amount the customer owes is positive.
 */
class TallyReceivables
{
    public function __construct(
        private readonly TallyCustomerGroups $groups,
        private readonly TallyVoucherTypes $voucherTypes,
    ) {}

    /**
     * Customers with a balance or any movement in the period.
     *
     * @return Collection<int, array{customer: string, salesman: string, is_salesman: bool, opening: float, added: float, cleared: float, outstanding: float, last_receipt: string|null}>
     */
    public function customers(string $company, CarbonInterface $from, CarbonInterface $to): Collection
    {
        $this->groups->load($company);

        $customers = $this->groups->customers();
        $openings = TallyMaster::query()
            ->where('company_name', $company)
            ->where('entity', 'ledger')
            ->pluck('opening_balance', 'name');
        $receiptTypes = TallyMaster::query()
            ->where('company_name', $company)
            ->where('entity', 'voucher_type')
            ->where('parent', 'Receipt')
            ->pluck('name')
            ->push('Receipt')
            ->unique()
            ->values()
            ->all();
        $movements = $this->movements($company, $customers, $receiptTypes, $from, $to)
            // The database may return a name in another case than the ledger's.
            ->keyBy(fn (object $row): string => mb_strtoupper($row->ledger_name));

        return collect($customers)
            ->map(function (string $customer) use ($openings, $movements): array {
                $moved = $movements->get(mb_strtoupper($customer));
                $opening = -(float) ($openings[$customer] ?? 0) - (float) ($moved->before ?? 0);
                $added = (float) ($moved->added ?? 0);
                $cleared = (float) ($moved->cleared ?? 0);
                $holder = $this->groups->holderOf($customer);

                return [
                    'customer' => $customer,
                    'salesman' => $holder,
                    'is_salesman' => $this->groups->isSalesman($holder),
                    'opening' => round($opening, 2),
                    'added' => round($added, 2),
                    'cleared' => round($cleared, 2),
                    'outstanding' => round($opening + $added - $cleared, 2),
                    'last_receipt' => isset($moved->last_receipt) ? substr((string) $moved->last_receipt, 0, 10) : null,
                ];
            })
            ->filter(fn (array $row): bool => $row['opening'] != 0 || $row['added'] != 0 || $row['cleared'] != 0)
            ->values();
    }

    /**
     * @param  array<int, string>  $ledgers
     * @param  list<string>  $receiptTypes
     * @return Collection<int, object>
     */
    private function movements(string $company, array $ledgers, array $receiptTypes, CarbonInterface $from, CarbonInterface $to): Collection
    {
        $start = $from->toDateString();
        $types = implode(',', array_fill(0, count($receiptTypes), '?'));

        return TallyLedgerPosting::query()
            // Left to itself MySQL walks every voucher and looks up its postings,
            // though only the customers' few are wanted.
            ->ignoreIndex('tally_ledger_postings_tally_voucher_id_foreign')
            ->join('tally_vouchers', 'tally_vouchers.id', '=', 'tally_ledger_postings.tally_voucher_id')
            ->where('tally_ledger_postings.company_name', $company)
            ->whereIn('tally_ledger_postings.ledger_name', $ledgers)
            ->whereNotIn('tally_vouchers.voucher_type', $this->voucherTypes->offBooks($company))
            ->where('tally_vouchers.is_cancelled', false)
            ->where('tally_vouchers.deleted_in_tally', false)
            ->where('tally_vouchers.voucher_date', '<=', $to->toDateString())
            ->toBase()
            ->groupBy('tally_ledger_postings.ledger_name')
            ->selectRaw('tally_ledger_postings.ledger_name as ledger_name')
            ->selectRaw('sum(case when tally_vouchers.voucher_date < ? then tally_ledger_postings.amount else 0 end) as `before`', [$start])
            ->selectRaw('sum(case when tally_vouchers.voucher_date >= ? and tally_ledger_postings.amount < 0 then -tally_ledger_postings.amount else 0 end) as added', [$start])
            ->selectRaw('sum(case when tally_vouchers.voucher_date >= ? and tally_ledger_postings.amount > 0 then tally_ledger_postings.amount else 0 end) as cleared', [$start])
            ->selectRaw("max(case when tally_ledger_postings.amount > 0 and tally_vouchers.voucher_type in ($types) then tally_vouchers.voucher_date end) as last_receipt", $receiptTypes)
            ->get();
    }
}
