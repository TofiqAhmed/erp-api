<?php

namespace App\Modules\Reporting\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\TallySync\Models\SalesmanCover;
use App\Modules\TallySync\Services\TallyCompanyContext;
use App\Modules\TallySync\Services\TallyCustomerGroups;
use App\Modules\TallySync\Services\TallyRecoveryReader;
use App\Modules\TallySync\Services\TallySalesmanMonths;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

/**
 * Each salesman's commission of a month: a percentage of the money the
 * salesman collected, from anyone's customers, less the VAT included in
 * it. Beside it stand the month's sales, those of covered days under the one
 * who covered.
 */
class SalesCommissionController extends Controller
{
    public function __construct(
        private readonly TallyCompanyContext $context,
        private readonly TallySalesmanMonths $months,
        private readonly TallyCustomerGroups $groups,
        private readonly TallyRecoveryReader $receipts,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('reports.recovery'), 403);

        $filters = $request->validate([
            'month' => ['required', 'date_format:Y-m'],
            'salesman' => ['nullable', 'array', 'max:100'],
            'salesman.*' => ['string', 'max:255'],
        ]);
        $rates = $this->rates($filters['month']);
        $company = $this->context->tallyCompany();
        $rows = $covers = collect();

        if ($company !== null && $this->context->canSee($request->user())) {
            $month = Carbon::createFromFormat('!Y-m', $filters['month']);
            $covers = SalesmanCover::query()
                ->during($company, $month, $month->copy()->endOfMonth())
                ->orderBy('salesman')
                ->orderBy('from_date')
                ->get();
            $rows = $this->rows($company, $month, $covers, $rates);
        }

        return response()->json([
            'month' => $filters['month'],
            'percent' => $rates['percent'],
            'vat_percent' => $rates['vat_percent'],
            'salesmen' => $rows
                ->when($filters['salesman'] ?? null, fn (Collection $rows, array $chosen) => $rows->whereIn('salesman', $chosen))
                ->sortByDesc('recovery')
                ->values(),
            'covers' => $covers,
            'salesman_options' => $rows->isEmpty() ? [] : $this->groups->salesmen(),
        ]);
    }

    /**
     * @param  string  $month  Y-m
     * @return array{percent: float|int, vat_percent: float|int}
     */
    private function rates(string $month): array
    {
        $rates = config('sales_sheet.commission');
        $earlier = collect($rates['percent_until'])->first(fn (float|int $percent, string $last): bool => $month <= $last);

        return ['percent' => $earlier ?? $rates['percent'], 'vat_percent' => $rates['vat_percent']];
    }

    /**
     * The salesmen who sold or collected in the month.
     *
     * @param  Collection<int, SalesmanCover>  $covers
     * @param  array{percent: float|int, vat_percent: float|int}  $rates
     * @return Collection<int, array{salesman: string, sales: float, sold: list<array{customers_of: string, from: string, to: string, sales: float}>, recovery: float, vat: float, without_vat: float, commission: float, payable: float}>
     */
    private function rows(string $company, Carbon $month, Collection $covers, array $rates): Collection
    {
        $this->groups->load($company);

        $sold = $this->sold($company, $month, $covers);
        // As the accountant totals it from Tally: a bank receipt at all the
        // customer was credited with, a cash one less its discount. The
        // halalas rounded off either way do not count.
        $recovery = $this->receipts->receipts($company, $month, $month->copy()->endOfMonth())
            ->groupBy('salesman')
            ->filter(fn (Collection $receipts, string $name): bool => $this->groups->isSalesman($name))
            ->map(fn (Collection $receipts): float => round($receipts->sum(
                fn (array $receipt): float => $receipt['credited'] - ($receipt['mode'] === 'cash' ? $receipt['discount'] - $receipt['rounded_off'] : 0)
            ), 2));

        return $sold->keys()->merge($recovery->keys())->unique()
            ->map(function (string $name) use ($sold, $recovery, $rates): array {
                $collected = $recovery[$name] ?? 0.0;
                $withoutVat = $collected * 100 / (100 + $rates['vat_percent']);
                $commission = $withoutVat * $rates['percent'] / 100;

                return [
                    'salesman' => $name,
                    'sales' => round(collect($sold[$name] ?? [])->sum('sales'), 2),
                    'sold' => $sold[$name] ?? [],
                    'recovery' => $collected,
                    'vat' => round($collected - $withoutVat, 2),
                    'without_vat' => round($withoutVat, 2),
                    'commission' => round($commission, 2),
                    'payable' => round($commission),
                ];
            })
            ->filter(fn (array $row): bool => $row['sales'] != 0 || $row['recovery'] != 0);
    }

    /**
     * Whose customers each salesman sold to, and on which days: the salesman's
     * own, but for the days another one covered them.
     *
     * @param  Collection<int, SalesmanCover>  $covers
     * @return Collection<string, list<array{customers_of: string, from: string, to: string, sales: float}>> by the one who sold
     */
    private function sold(string $company, Carbon $month, Collection $covers): Collection
    {
        $first = $month->toDateString();
        $last = $month->copy()->endOfMonth()->toDateString();
        $stretches = collect();

        foreach ($covers->groupBy('salesman') as $salesman => $own) {
            $next = $month->copy();

            foreach ($own as $cover) {
                $from = max($first, $cover->from_date->toDateString());
                $to = min($last, $cover->to_date->toDateString());
                $stretches->push([$salesman, $salesman, $next->toDateString(), Carbon::parse($from)->subDay()->toDateString()]);
                $stretches->push([$cover->covered_by, $salesman, $from, $to]);
                $next = Carbon::parse($to)->addDay();
            }

            $stretches->push([$salesman, $salesman, $next->toDateString(), $last]);
        }

        // Of each stretch of days, the sales by whose customers bought.
        $sales = $stretches->map(fn (array $stretch): array => [$stretch[2], $stretch[3]])
            ->push([$first, $last])
            ->filter(fn (array $days): bool => $days[0] <= $days[1])
            ->unique(fn (array $days): string => implode(' ', $days))
            ->mapWithKeys(fn (array $days): array => [implode(' ', $days) => $this->months
                ->customersBetween($company, Carbon::parse($days[0]), Carbon::parse($days[1]))
                ->groupBy('salesman')
                ->map(fn (Collection $rows): float => round($rows->sum('net_sales'), 2))]);

        return $sales["$first $last"]->keys()
            ->diff($covers->pluck('salesman'))
            ->map(fn (string $name): array => [$name, $name, $first, $last])
            ->concat($stretches)
            ->map(fn (array $stretch): array => [
                'seller' => $stretch[0], 'customers_of' => $stretch[1], 'from' => $stretch[2], 'to' => $stretch[3],
                'sales' => $sales["$stretch[2] $stretch[3]"][$stretch[1]] ?? 0.0,
            ])
            ->filter(fn (array $part): bool => $part['sales'] != 0)
            ->groupBy('seller')
            ->map(fn (Collection $parts): array => $parts->map(fn (array $part): array => Arr::except($part, 'seller'))->values()->all());
    }
}
