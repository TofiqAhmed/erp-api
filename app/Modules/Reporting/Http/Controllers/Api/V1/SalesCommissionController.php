<?php

namespace App\Modules\Reporting\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\TallySync\Services\TallyCompanyContext;
use App\Modules\TallySync\Services\TallyCustomerGroups;
use App\Modules\TallySync\Services\TallyReceiptVat;
use App\Modules\TallySync\Services\TallyRecoveryReader;
use App\Modules\TallySync\Services\TallySalesmanMonths;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Each salesman's commission of a month: a percentage of the money the
 * salesman collected, from anyone's customers, less the VAT of the bills it
 * paid.
 */
class SalesCommissionController extends Controller
{
    public function __construct(
        private readonly TallyCompanyContext $context,
        private readonly TallySalesmanMonths $months,
        private readonly TallyCustomerGroups $groups,
        private readonly TallyRecoveryReader $receipts,
        private readonly TallyReceiptVat $receiptVat,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('reports.recovery'), 403);

        $filters = $request->validate([
            'month' => ['required', 'date_format:Y-m'],
            'salesman' => ['nullable', 'array', 'max:100'],
            'salesman.*' => ['string', 'max:255'],
        ]);
        $rates = config('sales_sheet.commission');
        $company = $this->context->tallyCompany();
        $rows = $company !== null && $this->context->canSee($request->user())
            ? $this->rows($company, Carbon::createFromFormat('!Y-m', $filters['month']), $rates)
            : collect();

        return response()->json([
            'month' => $filters['month'],
            'percent' => $rates['percent'],
            'vat_percent' => $rates['vat_percent'],
            'salesmen' => $rows
                ->when($filters['salesman'] ?? null, fn (Collection $rows, array $chosen) => $rows->whereIn('salesman', $chosen))
                ->sortByDesc('recovery')
                ->values(),
        ]);
    }

    /**
     * The salesmen who sold or collected in the month.
     *
     * @param  array{percent: float|int, vat_percent: float|int}  $rates
     * @return Collection<int, array{salesman: string, sales: float, recovery: float, vat: float, unbilled: float, without_vat: float, commission: float, payable: float}>
     */
    private function rows(string $company, Carbon $month, array $rates): Collection
    {
        $this->groups->load($company);

        $sales = $this->months->customers($company, $month)
            ->groupBy('salesman')
            ->map(fn (Collection $rows): float => round($rows->sum('net_sales'), 2));
        // A discount is no money received; the halalas rounded off are left in.
        $received = fn (array $receipt): float => $receipt['credited'] - $receipt['discount'] + $receipt['rounded_off'];
        $recovery = $this->receiptVat->add($company, $this->receipts->receipts($company, $month, $month->copy()->endOfMonth()))
            ->groupBy('salesman')
            ->filter(fn (Collection $receipts, string $name): bool => $this->groups->isSalesman($name))
            ->map(fn (Collection $receipts): array => [
                'recovery' => round($receipts->sum($received), 2),
                // A discount takes its share of the VAT with it.
                'vat' => $receipts->sum(fn (array $receipt): float => $receipt['credited'] == 0 ? 0 : $received($receipt) / $receipt['credited']
                    * ($receipt['vat'] + $receipt['unbilled'] * $rates['vat_percent'] / (100 + $rates['vat_percent']))),
                'unbilled' => round($receipts->sum('unbilled'), 2),
            ]);

        return $sales->keys()->merge($recovery->keys())->unique()
            ->map(function (string $name) use ($sales, $recovery, $rates): array {
                $collected = $recovery[$name] ?? ['recovery' => 0.0, 'vat' => 0.0, 'unbilled' => 0.0];
                $vat = round($collected['vat'], 2);
                $withoutVat = $collected['recovery'] - $vat;
                $commission = $withoutVat * $rates['percent'] / 100;

                return [
                    'salesman' => $name,
                    'sales' => $sales[$name] ?? 0.0,
                    'recovery' => $collected['recovery'],
                    'vat' => $vat,
                    'unbilled' => $collected['unbilled'],
                    'without_vat' => round($withoutVat, 2),
                    'commission' => round($commission, 2),
                    'payable' => round($commission, 2),
                ];
            })
            ->filter(fn (array $row): bool => $row['sales'] != 0 || $row['recovery'] != 0);
    }
}
