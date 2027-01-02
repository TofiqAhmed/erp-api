<?php

namespace App\Modules\TallySync\Services;

use App\Modules\TallySync\Models\TallyLedgerPosting;
use App\Modules\TallySync\Models\TallyMaster;
use App\Modules\TallySync\Models\TallySale;
use App\Modules\TallySync\Models\TallyVoucher;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * What each salesman's customers bought and paid in a month, as posted to
 * their accounts: bills less returns, and receipts. A customer counts under
 * the salesman whose group it is in now, even when someone else collects.
 */
class TallySalesmanMonths
{
    public function __construct(
        private readonly TallyCustomerGroups $groups,
        private readonly TallyVoucherTypes $voucherTypes,
    ) {}

    /**
     * The first day the books have a voucher of.
     */
    public function booksFrom(string $company): ?Carbon
    {
        $first = TallyVoucher::query()->where('company_name', $company)->min('voucher_date');

        return $first === null ? null : Carbon::parse($first);
    }

    /**
     * The salesmen's customers with a bill, return or receipt in the month.
     *
     * @return Collection<int, array{customer: string, salesman: string, sales: float, returns: float, net_sales: float, recovery: float}>
     */
    public function customers(string $company, CarbonInterface $month): Collection
    {
        return $this->customersBetween($company, $month->copy()->startOfMonth(), $month->copy()->endOfMonth());
    }

    /**
     * What every customer bought each day, bills less returns: also those who
     * are no salesman's.
     *
     * @return Collection<int, array{customer: string, date: string, amount: float}> With the customer's name in upper case
     */
    public function sold(string $company, CarbonInterface $from, CarbonInterface $to): Collection
    {
        $this->groups->load($company);

        return TallyLedgerPosting::query()
            ->join('tally_vouchers', 'tally_vouchers.id', '=', 'tally_ledger_postings.tally_voucher_id')
            ->join('tally_sales', 'tally_sales.tally_voucher_id', '=', 'tally_vouchers.id')
            ->where('tally_ledger_postings.company_name', $company)
            ->whereIn('tally_ledger_postings.ledger_name', $this->groups->customers())
            ->whereIn('tally_sales.kind', [TallySale::KIND_SALE, TallySale::KIND_RETURN])
            ->whereNotIn('tally_vouchers.voucher_type', $this->voucherTypes->offBooks($company))
            ->where('tally_vouchers.is_cancelled', false)
            ->where('tally_vouchers.deleted_in_tally', false)
            ->whereBetween('tally_vouchers.voucher_date', [$from->toDateString(), $to->toDateString()])
            ->toBase()
            ->groupBy('tally_ledger_postings.ledger_name', 'tally_vouchers.voucher_date')
            ->selectRaw('tally_ledger_postings.ledger_name as ledger_name, tally_vouchers.voucher_date as day')
            // What the customer owes is negative in Tally.
            ->selectRaw('-sum(tally_ledger_postings.amount) as amount')
            ->get()
            ->map(fn (object $row): array => [
                'customer' => mb_strtoupper($row->ledger_name),
                'date' => substr((string) $row->day, 0, 10),
                'amount' => (float) $row->amount,
            ]);
    }

    /**
     * As customers(), of the days from one date to another.
     *
     * @return Collection<int, array{customer: string, salesman: string, sales: float, returns: float, net_sales: float, recovery: float}>
     */
    public function customersBetween(string $company, CarbonInterface $from, CarbonInterface $to): Collection
    {
        $this->groups->load($company);

        // The database may return a name in another case than the ledger's.
        $customers = collect($this->groups->customers())
            ->filter(fn (string $customer): bool => $this->groups->isSalesman($this->groups->holderOf($customer)))
            ->keyBy(fn (string $customer): string => mb_strtoupper($customer));
        $receiptTypes = TallyMaster::query()
            ->where('company_name', $company)
            ->where('entity', 'voucher_type')
            ->where('parent', 'Receipt')
            ->pluck('name')
            ->push('Receipt')
            ->unique()
            ->values()
            ->all();
        $types = implode(',', array_fill(0, count($receiptTypes), '?'));

        return TallyLedgerPosting::query()
            ->join('tally_vouchers', 'tally_vouchers.id', '=', 'tally_ledger_postings.tally_voucher_id')
            ->leftJoin('tally_sales', 'tally_sales.tally_voucher_id', '=', 'tally_vouchers.id')
            ->where('tally_ledger_postings.company_name', $company)
            ->whereIn('tally_ledger_postings.ledger_name', $customers->values())
            ->whereNotIn('tally_vouchers.voucher_type', $this->voucherTypes->offBooks($company))
            ->where('tally_vouchers.is_cancelled', false)
            ->where('tally_vouchers.deleted_in_tally', false)
            ->whereBetween('tally_vouchers.voucher_date', [$from->toDateString(), $to->toDateString()])
            ->toBase()
            ->groupBy('tally_ledger_postings.ledger_name')
            ->selectRaw('tally_ledger_postings.ledger_name as ledger_name')
            // Tally's sign is turned round for bills: what the customer owes is positive.
            ->selectRaw('sum(case when tally_sales.kind = ? then -tally_ledger_postings.amount else 0 end) as sales', [TallySale::KIND_SALE])
            ->selectRaw('sum(case when tally_sales.kind = ? then tally_ledger_postings.amount else 0 end) as returned', [TallySale::KIND_RETURN])
            ->selectRaw("sum(case when tally_vouchers.voucher_type in ($types) then tally_ledger_postings.amount else 0 end) as recovery", $receiptTypes)
            ->get()
            ->map(function (object $row) use ($customers): array {
                $customer = $customers[mb_strtoupper($row->ledger_name)];

                return [
                    'customer' => $customer,
                    'salesman' => $this->groups->holderOf($customer),
                    'sales' => round((float) $row->sales, 2),
                    'returns' => round((float) $row->returned, 2),
                    'net_sales' => round((float) $row->sales - (float) $row->returned, 2),
                    'recovery' => round((float) $row->recovery, 2),
                ];
            })
            ->filter(fn (array $row): bool => $row['sales'] != 0 || $row['returns'] != 0 || $row['recovery'] != 0)
            ->values();
    }
}
