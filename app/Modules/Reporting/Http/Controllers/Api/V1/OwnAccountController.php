<?php

namespace App\Modules\Reporting\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Reporting\Services\CommissionBasis;
use App\Modules\Reporting\Services\OwnSales;
use App\Modules\Reporting\Services\SalesReportBills;
use App\Modules\Sales\Services\SalesAreaCovers;
use App\Modules\TallySync\Models\TallySale;
use App\Modules\TallySync\Services\TallyCompanyContext;
use App\Modules\TallySync\Services\TallyCustomerBills;
use App\Modules\TallySync\Services\TallyCustomerGroups;
use App\Modules\TallySync\Services\TallyReceivables;
use App\Modules\TallySync\Services\TallyRecoveryReader;
use App\Modules\TallySync\Services\TallySalesmanMonths;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * A salesman's own account, on their dashboard: what their customers owe, and
 * what they sold, collected and earned in each month of a year.
 */
class OwnAccountController extends Controller
{
    /** Bills of this many days or more are overdue, as in the recovery report. */
    private const OVERDUE_FROM = 60;

    public function __construct(
        private readonly TallyCompanyContext $context,
        private readonly OwnSales $ownSales,
        private readonly TallyCustomerGroups $groups,
        private readonly SalesAreaCovers $areaCovers,
    ) {}

    public function balances(Request $request, TallyReceivables $receivables, TallyCustomerBills $bills): JsonResponse
    {
        $today = CarbonImmutable::today();
        [$company, $salesmen] = $this->own($request);
        $customers = collect();

        if ($company !== null) {
            $owing = $receivables->customers($company, $today, $today)
                ->whereIn('salesman', $salesmen)
                ->where('outstanding', '!=', 0);
            $accounts = $this->groups->accountNumbers($company);
            $open = $bills->open($company, $owing->where('outstanding', '>', 0)->pluck('customer')->all(), $today);

            $customers = $owing->map(function (array $row) use ($accounts, $open): array {
                $own = collect($open[$row['customer']] ?? []);
                $old = $own->where('days', '>=', self::OVERDUE_FROM);

                return [
                    'customer' => $row['customer'],
                    'account_no' => $accounts[$row['customer']] ?? null,
                    'last_receipt' => $row['last_receipt'],
                    'outstanding' => $row['outstanding'],
                    'overdue' => round($old->sum('pending'), 2),
                    'days' => $own->max('days'),
                    // Some of it has no date in the ERP, so it may be older still.
                    'or_more' => $own->contains('undated', true),
                    'bills' => $own->all(),
                ];
            })->sortByDesc('outstanding')->values();
        }

        return response()->json([
            'as_of' => $today->toDateString(),
            'over' => self::OVERDUE_FROM,
            'due' => round($customers->sum('outstanding'), 2),
            'overdue' => round($customers->sum('overdue'), 2),
            'customers' => $customers,
        ]);
    }

    public function months(Request $request, TallySalesmanMonths $books, TallyRecoveryReader $reader, SalesReportBills $bills): JsonResponse
    {
        $today = CarbonImmutable::today();
        $year = (int) ($request->validate(['year' => ['nullable', 'integer', 'between:2000,2100']])['year'] ?? $today->year);
        $percent = config('sales_sheet.commission.salesman_percent');
        [$company, $salesmen] = $this->own($request);
        $booksFrom = $company === null ? null : $books->booksFrom($company);
        $months = $receipts = collect();

        if ($booksFrom !== null) {
            $from = CarbonImmutable::create($year)->max($booksFrom->copy()->startOfMonth());
            $to = CarbonImmutable::create($year, 12, 31)->min($today);
            $sales = $this->sales($bills, $company, $salesmen, $from, $to);
            $receipts = $this->receipts($reader, $company, $salesmen, $from, $to);
            $collected = $receipts->groupBy(fn (array $receipt): string => substr($receipt['date'], 0, 7));

            for ($month = $from; $month <= $to; $month = $month->addMonth()) {
                $key = $month->format('Y-m');
                $recovery = round(($collected[$key] ?? collect())->sum('amount'), 2);
                $withoutVat = CommissionBasis::withoutVat($recovery);
                $months->push([
                    'month' => $key,
                    'sales' => $sales[$key] ?? 0.0,
                    'recovery' => $recovery,
                    'without_vat' => round($withoutVat, 2),
                    'commission' => round($withoutVat * $percent / 100, 2),
                ]);
            }
        }

        return response()->json([
            'year' => $year,
            'years' => $booksFrom === null ? [] : range($today->year, $booksFrom->year),
            'percent' => $percent,
            'months' => $months,
            'receipts' => $receipts,
        ]);
    }

    /**
     * The books and whose they are read for. No company when there is nothing
     * the login may see: without a salesman nothing would narrow the figures.
     *
     * @return array{0: string|null, 1: list<string>}
     */
    private function own(Request $request): array
    {
        $salesmen = $this->ownSales->salesmen($request->user());
        $visible = $salesmen !== [] && $this->context->canSee($request->user());

        return [$visible ? $this->context->tallyCompany() : null, $salesmen];
    }

    /**
     * Less returns, with VAT, as the dashboard's other sales figures.
     *
     * @param  list<string>  $salesmen
     * @return Collection<string, float> By month, as 2026-11
     */
    private function sales(SalesReportBills $bills, string $company, array $salesmen, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        return $bills->query($company, $from->toDateString(), $to->toDateString(), ['salesman' => $salesmen])
            ->toBase()
            ->groupBy('voucher_date', 'kind')
            ->selectRaw('voucher_date, kind, sum(amount) as amount')
            ->get()
            ->groupBy(fn (object $row): string => substr((string) $row->voucher_date, 0, 7))
            ->map(fn (Collection $rows): float => round(
                $rows->where('kind', TallySale::KIND_SALE)->sum('amount') - $rows->where('kind', TallySale::KIND_RETURN)->sum('amount'), 2
            ));
    }

    /**
     * The receipts that count for the salesmen: what they collected, from
     * anyone's customers, with the locations they covered and without those
     * covered for them. One voucher
     * often holds many customers' money; its amount is less any discount, which
     * Tally keeps for the voucher and not for each customer.
     *
     * @param  list<string>  $salesmen
     * @return Collection<int, array{date: string, voucher_number: string|null, mode: string, amount: float, lines: list<array{account_no: string|null, customer: string, receipt_no: string|null, amount: float}>}>
     */
    private function receipts(TallyRecoveryReader $reader, string $company, array $salesmen, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        $accounts = $this->groups->accountNumbers($company);

        return $this->areaCovers->receipts($company, $reader->receipts($company, $from, $to))
            ->whereIn('salesman', $salesmen)
            ->map(fn (array $receipt): array => [
                'date' => $receipt['date'],
                'voucher_number' => $receipt['voucher_number'],
                'mode' => $receipt['mode'],
                'amount' => round(CommissionBasis::collected($receipt), 2),
                'lines' => array_map(fn (array $line): array => ['account_no' => $accounts[$line['customer']] ?? null, ...$line], $receipt['lines']),
            ])
            ->sortByDesc('date')
            ->values();
    }
}
