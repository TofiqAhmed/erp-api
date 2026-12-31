<?php

namespace App\Modules\Reporting\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Sales\Services\SalesAreaCovers;
use App\Modules\TallySync\Services\TallyCompanyContext;
use App\Modules\TallySync\Services\TallyCustomerGroups;
use App\Modules\TallySync\Services\TallyRecoveryReader;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Money recovered from customers, salesman by salesman, from Tally's cash and
 * bank receipts, compared with the period of the same length right before.
 *
 * "Recovered" is money received: what the customers were credited with, less
 * any discount given on the receipt. Customer and receipt rows show what the
 * customer was credited with, since Tally gives one discount per voucher.
 */
class RecoveryReportController extends Controller
{
    private const DEFAULT_DAYS = 30;

    private const MAX_RECEIPTS = 1000;

    /** What the receipts can be sorted by, with the row's value to sort on. */
    private const RECEIPT_SORTS = [
        'date' => 'date', 'voucher' => 'voucher_number', 'receipt' => 'receipt_no', 'account' => 'account_no', 'customer' => 'customer',
        'salesman' => 'salesman', 'mode' => 'mode', 'amount' => 'amount',
    ];

    /** Money that no salesman brought in. */
    private const NOT_SALESMEN = [TallyRecoveryReader::OFFICE, TallyRecoveryReader::COUNTER, TallyRecoveryReader::UNASSIGNED];

    public function __construct(
        private readonly TallyCompanyContext $context,
        private readonly TallyRecoveryReader $reader,
        private readonly TallyCustomerGroups $groups,
        private readonly SalesAreaCovers $areaCovers,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('reports.recovery'), 403);

        $filters = $request->validate([
            'days' => ['nullable', 'integer', 'min:1', 'max:366'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'salesman' => ['nullable', 'array', 'max:100'],
            'salesman.*' => ['string', 'max:255'],
            'mode' => ['nullable', 'string', 'in:cash,bank'],
            'customer' => ['nullable', 'string', 'max:255'],
            'search' => ['nullable', 'string', 'max:255'],
            'receipt_sort' => ['nullable', 'string', 'in:'.implode(',', array_keys(self::RECEIPT_SORTS))],
            'direction' => ['nullable', 'string', 'in:asc,desc'],
            // Whose commission it counts for, not who collected: they differ for covered locations.
            'for_commission' => ['nullable', 'boolean'],
        ]);

        $company = $this->context->tallyCompany();

        // Users of another company, and every user before Tally first reports, see nothing.
        if ($company === null || ! $this->context->canSee($request->user())) {
            return response()->json([
                'period' => null, 'summary' => $this->summary(collect(), collect()),
                'salesmen' => [], 'daily' => [], 'customers' => [], 'receipts' => [], 'receipts_total' => 0, 'discounts' => [],
                'salesman_options' => [],
            ]);
        }

        $to = isset($filters['to']) ? Carbon::parse($filters['to']) : today();
        $from = isset($filters['from'])
            ? Carbon::parse($filters['from'])
            : $to->copy()->subDays(($filters['days'] ?? self::DEFAULT_DAYS) - 1);

        abort_if($from->diffInDays($to) > 366, 422, 'Choose a period of one year or less.');

        $length = (int) $from->diffInDays($to) + 1;
        $previousTo = $from->copy()->subDay();
        $previousFrom = $previousTo->copy()->subDays($length - 1);

        $allCurrent = $this->reader->receipts($company, $from, $to);
        $allPrevious = $this->reader->receipts($company, $previousFrom, $previousTo);
        if (! empty($filters['for_commission'])) {
            $allCurrent = $this->areaCovers->receipts($company, $allCurrent);
            $allPrevious = $this->areaCovers->receipts($company, $allPrevious);
        }
        $accounts = $this->groups->accountNumbers($company);
        $current = $this->filtered($allCurrent, $filters, $accounts);
        $previous = $this->filtered($allPrevious, $filters, $accounts);
        $rows = $this->receiptRows($current)->map(fn (array $row): array => ['account_no' => $accounts[$row['customer']] ?? null, ...$row]);
        // Sorted here, as only the first MAX_RECEIPTS are sent.
        $receipts = $this->sorted($rows, self::RECEIPT_SORTS[$filters['receipt_sort'] ?? 'date'], $filters['direction'] ?? 'desc');

        return response()->json([
            'period' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'days' => $length,
                'previous_from' => $previousFrom->toDateString(),
                'previous_to' => $previousTo->toDateString(),
            ],
            'summary' => $this->summary($current, $previous),
            'salesmen' => $this->salesmanRows($current, $previous),
            'daily' => $this->dailyRows($current),
            'customers' => $this->customerRows($current, $accounts),
            'receipts' => $receipts->take(self::MAX_RECEIPTS),
            'receipts_total' => $receipts->count(),
            'discounts' => $this->discountRows($current),
            'salesman_options' => $allCurrent->concat($allPrevious)->pluck('salesman')->unique()
                ->sortBy(fn (string $name): array => [in_array($name, self::NOT_SALESMEN, true), $name])
                ->values(),
        ]);
    }

    /**
     * The receipts of the chosen salesmen, one way of paying, or the lines of
     * one customer (by exact name) or whose customer, account number or
     * paper receipt number matches the search. When only some of
     * a voucher's lines match, they take their share of its discount.
     *
     * @param  Collection<int, array<string, mixed>>  $receipts
     * @param  array<string, mixed>  $filters
     * @param  array<string, string>  $accounts  Account number by customer
     * @return Collection<int, array<string, mixed>>
     */
    private function filtered(Collection $receipts, array $filters, array $accounts): Collection
    {
        $search = trim($filters['search'] ?? '');
        $customer = $filters['customer'] ?? null;

        return $receipts
            ->when($filters['salesman'] ?? null, fn (Collection $rows, array $salesmen) => $rows->whereIn('salesman', $salesmen))
            ->when($filters['mode'] ?? null, fn (Collection $rows, string $mode) => $rows->where('mode', $mode))
            ->when($search !== '' || $customer !== null, fn (Collection $rows) => $rows
                ->map(function (array $receipt) use ($search, $customer, $accounts): array {
                    $lines = array_values(array_filter($receipt['lines'], fn (array $line): bool => ($customer === null || $line['customer'] === $customer)
                        && ($search === '' || mb_stripos($line['customer'], $search) !== false || $line['receipt_no'] === $search || ($accounts[$line['customer']] ?? null) === $search)));
                    $credited = array_sum(array_column($lines, 'amount'));
                    $share = $receipt['credited'] != 0 ? $credited / $receipt['credited'] : 0;

                    return [...$receipt, 'lines' => $lines, 'credited' => $credited, 'discount' => $receipt['discount'] * $share];
                })
                ->filter(fn (array $receipt): bool => $receipt['lines'] !== []))
            ->values();
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $receipts
     * @return array{cash: float, bank: float, recovered: float, discount: float}
     */
    private function money(Collection $receipts): array
    {
        $received = fn (Collection $rows): float => round($rows->sum('credited') - $rows->sum('discount'), 2);

        return [
            'cash' => $received($receipts->where('mode', 'cash')),
            'bank' => $received($receipts->where('mode', 'bank')),
            'recovered' => $received($receipts),
            'discount' => round($receipts->sum('discount'), 2),
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $current
     * @param  Collection<int, array<string, mixed>>  $previous
     * @return array<string, mixed>
     */
    private function summary(Collection $current, Collection $previous): array
    {
        $money = $this->money($current);
        $before = $this->money($previous)['recovered'];

        return [
            ...$money,
            'by_salesmen' => $this->money($current->whereNotIn('salesman', self::NOT_SALESMEN))['recovered'],
            'by_others' => $this->money($current->whereIn('salesman', self::NOT_SALESMEN))['recovered'],
            'previous_recovered' => $before,
            'change_pct' => $this->change($money['recovered'], $before),
        ];
    }

    /**
     * Salesmen first, most recovered on top; the office, the counter and what
     * could not be assigned come last.
     *
     * @param  Collection<int, array<string, mixed>>  $current
     * @param  Collection<int, array<string, mixed>>  $previous
     * @return Collection<int, array<string, mixed>>
     */
    private function salesmanRows(Collection $current, Collection $previous): Collection
    {
        $total = $this->money($current)['recovered'];
        $before = $previous->groupBy('salesman')->map(fn (Collection $rows): float => $this->money($rows)['recovered']);
        $now = $current->groupBy('salesman');

        return $now->keys()->merge($before->keys())->unique()
            ->map(function (string $salesman) use ($now, $before, $total): array {
                $receipts = $now->get($salesman, collect());
                $lines = $receipts->flatMap(fn (array $receipt): array => $receipt['lines']);
                $money = $this->money($receipts);
                $previousRecovered = $before->get($salesman, 0.0);

                return [
                    'salesman' => $salesman,
                    'is_salesman' => ! in_array($salesman, self::NOT_SALESMEN, true),
                    ...$money,
                    'customers' => $lines->pluck('customer')->unique()->count(),
                    'receipts' => $lines->count(),
                    'days' => $receipts->pluck('date')->unique()->count(),
                    'last_date' => $receipts->max('date'),
                    'share_pct' => $total > 0 ? round($money['recovered'] / $total * 100, 1) : null,
                    'previous_recovered' => $previousRecovered,
                    'change_pct' => $this->change($money['recovered'], $previousRecovered),
                ];
            })
            ->sortBy([['is_salesman', 'desc'], ['recovered', 'desc']])
            ->values();
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $receipts
     * @return Collection<int, array<string, mixed>>
     */
    private function dailyRows(Collection $receipts): Collection
    {
        return $receipts
            ->groupBy('date')
            ->map(fn (Collection $rows, string $date): array => ['date' => $date, ...$this->money($rows)])
            ->sortKeys()
            ->values();
    }

    /**
     * One row per customer and salesman: another salesman may collect too.
     *
     * @param  Collection<int, array<string, mixed>>  $receipts
     * @param  array<string, string>  $accounts  Account number by customer
     * @return Collection<int, array<string, mixed>>
     */
    private function customerRows(Collection $receipts, array $accounts): Collection
    {
        return $this->receiptRows($receipts)
            ->groupBy(fn (array $row): string => $row['salesman']."\0".$row['customer'])
            ->map(fn (Collection $rows): array => [
                'customer' => $rows->first()['customer'],
                'account_no' => $accounts[$rows->first()['customer']] ?? null,
                'salesman' => $rows->first()['salesman'],
                'receipts' => $rows->count(),
                'cash' => round($rows->where('mode', 'cash')->sum('amount'), 2),
                'bank' => round($rows->where('mode', 'bank')->sum('amount'), 2),
                'amount' => round($rows->sum('amount'), 2),
                'last_date' => $rows->max('date'),
            ])
            ->sortByDesc('amount')
            ->values();
    }

    /**
     * One row per customer line, latest first.
     *
     * @param  Collection<int, array<string, mixed>>  $receipts
     * @return Collection<int, array<string, mixed>>
     */
    private function receiptRows(Collection $receipts): Collection
    {
        return $receipts
            ->flatMap(fn (array $receipt): array => array_map(fn (array $line): array => [
                'date' => $receipt['date'],
                'voucher_number' => $receipt['voucher_number'],
                'mode' => $receipt['mode'],
                'salesman' => $receipt['salesman'],
                ...$line,
            ], $receipt['lines']))
            ->sortByDesc('date')
            ->values();
    }

    /**
     * Rows equal in the column stay latest first; a row with nothing in it
     * comes last either way.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return Collection<int, array<string, mixed>>
     */
    private function sorted(Collection $rows, string $column, string $direction): Collection
    {
        $sign = $direction === 'asc' ? 1 : -1;

        return $rows->sort(function (array $a, array $b) use ($column, $sign): int {
            [$left, $right] = [$a[$column], $b[$column]];

            return match (true) {
                $left === null || $right === null => ($left === null) <=> ($right === null),
                is_string($left) => $sign * strnatcasecmp($left, $right),
                default => $sign * ($left <=> $right),
            };
        })->values();
    }

    /**
     * One row per voucher that gave a discount, latest first: Tally gives it
     * on the voucher, not to one of its customers.
     *
     * @param  Collection<int, array<string, mixed>>  $receipts
     * @return Collection<int, array<string, mixed>>
     */
    private function discountRows(Collection $receipts): Collection
    {
        return $receipts
            ->filter(fn (array $receipt): bool => round($receipt['discount'], 2) != 0)
            ->map(fn (array $receipt): array => [
                'date' => $receipt['date'],
                'voucher_number' => $receipt['voucher_number'],
                'mode' => $receipt['mode'],
                'salesman' => $receipt['salesman'],
                'customers' => array_values(array_unique(array_column($receipt['lines'], 'customer'))),
                'ledgers' => $receipt['discount_ledgers'],
                'credited' => round($receipt['credited'], 2),
                'discount' => round($receipt['discount'], 2),
                'received' => round($receipt['credited'] - $receipt['discount'], 2),
            ])
            ->sortByDesc('date')
            ->values();
    }

    private function change(float $current, float $previous): ?float
    {
        return $previous > 0 ? round(($current - $previous) / $previous * 100, 1) : null;
    }
}
