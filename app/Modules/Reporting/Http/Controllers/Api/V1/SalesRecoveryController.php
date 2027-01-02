<?php

namespace App\Modules\Reporting\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Sales\Services\SalesAreaCovers;
use App\Modules\TallySync\Services\TallyCompanyContext;
use App\Modules\TallySync\Services\TallyCustomerGroups;
use App\Modules\TallySync\Services\TallyRecoveryReader;
use App\Modules\TallySync\Services\TallySalesmanMonths;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Each salesman's sales of a month, and the cash and bank money the
 * salesman collected in it, beside the same month last year and the three
 * months before, or one month's customers of a salesman.
 */
class SalesRecoveryController extends Controller
{
    private const MONTHS_BEFORE = 3;

    public function __construct(
        private readonly TallyCompanyContext $context,
        private readonly TallySalesmanMonths $months,
        private readonly TallyCustomerGroups $groups,
        private readonly TallyRecoveryReader $receipts,
        private readonly SalesAreaCovers $areaCovers,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('reports.recovery'), 403);

        $filters = $request->validate([
            'month' => ['required', 'date_format:Y-m'],
            'salesman' => ['nullable', 'array', 'max:100'],
            'salesman.*' => ['string', 'max:255'],
        ]);
        $company = $this->context->tallyCompany();
        $booksFrom = $company !== null && $this->context->canSee($request->user()) ? $this->months->booksFrom($company) : null;

        // Users of another company, and every user before Tally first reports, see nothing.
        if ($booksFrom === null) {
            return response()->json(['books_from' => null, 'months' => [], 'salesmen' => [], 'salesman_options' => []]);
        }

        $month = Carbon::createFromFormat('!Y-m', $filters['month']);
        $months = collect([$month->copy()->subYear(), $month])
            ->concat(collect(range(1, self::MONTHS_BEFORE))->map(fn (int $back): Carbon => $month->copy()->subMonths($back)))
            ->map(fn (Carbon $of): array => $this->figures($company, $of, $booksFrom));
        $collected = $months[1]['collected'];
        $names = $months->flatMap(fn (array $of): Collection => $of['figures']->keys())->unique();

        return response()->json([
            'books_from' => $booksFrom->toDateString(),
            'months' => $months->map(fn (array $of): array => ['month' => $of['month'], 'source' => $of['source']]),
            'salesmen' => $names
                ->when($filters['salesman'] ?? null, fn (Collection $names, array $chosen) => $names->intersect($chosen))
                ->map(fn (string $name): array => [
                    'salesman' => $name,
                    'months' => (object) $months->mapWithKeys(fn (array $of): array => [$of['month'] => $of['figures'][$name] ?? null])->all(),
                    'collected' => $collected[$name] ?? null,
                ])
                ->sortByDesc(fn (array $row): float => $row['months']->{$filters['month']}['sales'] ?? 0.0)
                ->values(),
            'salesman_options' => $names->sort()->values(),
        ]);
    }

    /**
     * The customers behind a salesman's figures of one month, and who
     * collected from each.
     */
    public function customers(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('reports.recovery'), 403);

        $filters = $request->validate([
            'month' => ['required', 'date_format:Y-m'],
            'salesman' => ['required', 'string', 'max:255'],
            // Only some days of the month.
            'from' => ['nullable', 'required_with:to', 'date_format:Y-m-d'],
            'to' => ['nullable', 'required_with:from', 'date_format:Y-m-d', 'after_or_equal:from'],
            // As the commission counts them: of one covered location, or without those others covered.
            'area_cover' => ['nullable', 'integer'],
            'less_covers' => ['nullable', 'boolean'],
        ]);
        $company = $this->context->tallyCompany();

        if ($company === null || ! $this->context->canSee($request->user())) {
            return response()->json(['customers' => []]);
        }

        $month = Carbon::createFromFormat('!Y-m', $filters['month']);
        $from = isset($filters['from']) ? Carbon::parse($filters['from']) : $month;
        $to = isset($filters['to']) ? Carbon::parse($filters['to']) : $month->copy()->endOfMonth();
        $accounts = $this->groups->accountNumbers($company);
        $collectors = $this->collectors($company, $from, $to);

        if (isset($filters['area_cover'])) {
            $cover = $this->areaCovers->during($company, $from, $to)->firstWhere('id', $filters['area_cover']) ?? abort(404);
            $rows = $this->areaCovers->customers($company, $cover, $from, $to);
        } else {
            $rows = $this->months->customersBetween($company, $from, $to)->where('salesman', $filters['salesman']);
            $rows = empty($filters['less_covers']) ? $rows : $this->areaCovers->without($company, $filters['salesman'], $rows, $from, $to);
        }

        return response()->json([
            'customers' => $rows
                ->sortByDesc('net_sales')
                ->map(fn (array $row): array => [
                    ...$row,
                    'account_no' => $accounts[$row['customer']] ?? null,
                    'collectors' => $collectors[mb_strtoupper($row['customer'])] ?? [],
                ])
                ->values(),
        ]);
    }

    /**
     * Who took each customer's money in the days, the most first.
     *
     * @return Collection<string, list<array{name: string, amount: float}>> By the customer's upper-case name
     */
    private function collectors(string $company, Carbon $from, Carbon $to): Collection
    {
        return $this->receipts->receipts($company, $from, $to)
            ->flatMap(fn (array $receipt): array => array_map(fn (array $line): array => [
                'customer' => mb_strtoupper($line['customer']), 'name' => $receipt['salesman'], 'amount' => $line['amount'],
            ], $receipt['lines']))
            ->groupBy('customer')
            ->map(fn (Collection $lines): array => $lines
                ->groupBy('name')
                ->map(fn (Collection $own, string $name): array => ['name' => $name, 'amount' => round($own->sum('amount'), 2)])
                ->sortByDesc('amount')
                ->values()
                ->all());
    }

    /**
     * What each salesman brought in during the month, from anyone's customers,
     * less discounts.
     *
     * @return Collection<string, array{cash: float, bank: float}>
     */
    private function collected(string $company, Carbon $month): Collection
    {
        $this->groups->load($company);
        $received = fn (Collection $rows): float => round($rows->sum('credited') - $rows->sum('discount'), 2);

        return $this->receipts->receipts($company, $month, $month->copy()->endOfMonth())
            ->groupBy('salesman')
            ->filter(fn (Collection $receipts, string $name): bool => $this->groups->isSalesman($name))
            ->map(fn (Collection $receipts): array => [
                'cash' => $received($receipts->where('mode', 'cash')),
                'bank' => $received($receipts->where('mode', 'bank')),
            ]);
    }

    /**
     * Sales, less returns, are to the salesman's own customers; the recovery is
     * what the salesman collected, from anyone's. Nobody has figures in a
     * month before Tally's books began.
     *
     * @return array{month: string, source: 'tally'|null, figures: Collection<string, array{sales: float, returns: float, recovery: float}>, collected: Collection<string, array{cash: float, bank: float}>}
     */
    private function figures(string $company, Carbon $month, Carbon $booksFrom): array
    {
        $key = $month->format('Y-m');

        if ($month->copy()->endOfMonth()->lt($booksFrom)) {
            return ['month' => $key, 'source' => null, 'figures' => collect(), 'collected' => collect()];
        }

        $sold = $this->months->customers($company, $month)->groupBy('salesman');
        $collected = $this->collected($company, $month);

        return [
            'month' => $key,
            'source' => 'tally',
            'figures' => $sold->keys()->merge($collected->keys())->unique()->mapWithKeys(fn (string $name): array => [$name => [
                'sales' => round(($sold[$name] ?? collect())->sum('net_sales'), 2),
                'returns' => round(($sold[$name] ?? collect())->sum('returns'), 2),
                'recovery' => round(array_sum($collected[$name] ?? []), 2),
            ]]),
            'collected' => $collected,
        ];
    }
}
