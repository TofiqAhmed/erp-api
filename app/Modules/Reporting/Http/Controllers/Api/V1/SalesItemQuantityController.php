<?php

namespace App\Modules\Reporting\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Reporting\Services\SalesReportBills;
use App\Modules\TallySync\Models\TallyMaster;
use App\Modules\TallySync\Services\TallyCompanyContext;
use App\Modules\TallySync\Services\TallyCustomerGroups;
use App\Modules\TallySync\Services\TallyStockItemNames;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * How many of each item every salesman's customers bought in a period, less
 * what they returned: every item Tally has, sold or not. Those of the salesmen's
 * monthly sheet come first, in its order, then the others by name.
 */
class SalesItemQuantityController extends Controller
{
    /** Bills made out to the cash ledger, which are no salesman's. */
    private const CASH = 'Cash bills';

    public function __construct(
        private readonly TallyCompanyContext $context,
        private readonly TallyCustomerGroups $groups,
        private readonly TallyStockItemNames $itemNames,
        private readonly SalesReportBills $bills,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('reports.sales'), 403);

        $filters = $request->validate([
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after_or_equal:from'],
            ...SalesReportBills::RULES,
        ]);
        $company = $this->context->tallyCompany();

        // Users of another company, and every user before Tally first reports, see nothing.
        if ($company === null || ! $this->context->canSee($request->user())) {
            return response()->json(['salesmen' => [], 'items' => [], 'not_in_tally' => []]);
        }

        $this->groups->load($company);
        $rows = $this->bills
            ->query($company, Carbon::parse($filters['from'])->toDateString(), Carbon::parse($filters['to'])->toDateString(), $filters)
            ->join('tally_stock_lines', 'tally_stock_lines.tally_voucher_id', '=', 'tally_sales.tally_voucher_id')
            ->toBase()
            ->selectRaw('tally_stock_lines.stock_item, tally_sales.party_ledger, max(tally_stock_lines.unit) as unit, -sum(tally_stock_lines.qty) as qty')
            ->groupBy('tally_stock_lines.stock_item', 'tally_sales.party_ledger')
            ->get()
            ->each(function (object $row): void {
                $ledger = (string) $row->party_ledger;
                $row->salesman = $this->groups->isCustomer($ledger) ? $this->groups->holderOf($ledger) : self::CASH;
            });
        $sold = $rows->groupBy('stock_item');

        // Earlier names first, so that a name an item has now wins.
        $stock = TallyMaster::query()
            ->where('company_name', $company)
            ->where('entity', 'stock_item')
            ->get(['name', 'deleted_in_tally']);
        $names = collect($this->itemNames->current($company))
            ->mapWithKeys(fn (string $now, string $old): array => [$this->key($old) => $now])
            ->merge($stock->pluck('name')->mapWithKeys(fn (string $name): array => [$this->key($name) => $name]));
        $sheet = collect(config('sales_sheet.items'))->map(fn (string $item): ?string => $names[$this->key($item)] ?? null);
        $listed = $sheet->filter();
        // Sold items by the name on their bills, as one deleted in Tally since still has them.
        $others = $sold->keys()
            ->merge($stock->where('deleted_in_tally', false)->pluck('name'))
            ->unique()
            ->diff($listed)
            ->sort(SORT_NATURAL | SORT_FLAG_CASE);

        return response()->json([
            'salesmen' => $rows->pluck('salesman')
                ->merge($filters['salesman'] ?? [])
                ->unique()
                ->sortBy(fn (string $name): array => [$name === self::CASH, ! $this->groups->isSalesman($name), $name])
                ->map(fn (string $name): array => ['name' => $name, 'is_cash' => $name === self::CASH])
                ->values(),
            'items' => $listed
                ->map(fn (string $item, string $label): array => $this->item($item, $label, $sold->get($item, collect())))
                ->values()
                ->concat($others
                    ->map(fn (string $item): array => $this->item($item, null, $sold->get($item, collect())))
                    ->values()),
            // Said on the page, so that a missing item is not taken for one not sold.
            'not_in_tally' => $sheet->filter(fn (?string $item): bool => $item === null)->keys(),
        ]);
    }

    /**
     * Tally's names have stray double spaces, easily lost in typing them.
     */
    private function key(string $name): string
    {
        return Str::upper(Str::squish($name));
    }

    /**
     * @param  Collection<int, object>  $rows
     * @return array{stock_item: string, label: string|null, unit: string|null, total: float, qty: object}
     */
    private function item(string $item, ?string $label, Collection $rows): array
    {
        return [
            'stock_item' => $item,
            'label' => $label,
            'unit' => $rows->max('unit'),
            'total' => $this->rounded($rows->sum('qty')),
            'qty' => (object) $rows->groupBy('salesman')->map(fn (Collection $own): float => $this->rounded($own->sum('qty')))->all(),
        ];
    }

    /** Without the minus that -0.0 would show. */
    private function rounded(float $qty): float
    {
        return round($qty, 3) + 0.0;
    }
}
