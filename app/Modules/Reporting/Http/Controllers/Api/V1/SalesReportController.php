<?php

namespace App\Modules\Reporting\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Inventory\Services\TallyProductLookup;
use App\Modules\Reporting\Services\OwnSales;
use App\Modules\Reporting\Services\SalesReportBills;
use App\Modules\TallySync\Models\TallySale;
use App\Modules\TallySync\Models\TallyStockLine;
use App\Modules\TallySync\Services\TallyCompanyContext;
use App\Modules\TallySync\Services\TallyCustomerGroups;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Sales from the Tally invoices and sales returns the Tally sync brings in:
 * by day, voucher type, customer, category and product, compared with the
 * period of the same length right before. The voucher type, salesman and
 * customer filters choose the bills every figure is made from.
 *
 * Bill totals include VAT, as Tally's do; product and category figures are
 * the item lines' amounts, before VAT. Tally's bills carry no cost of the
 * goods sold, so there is no cost or gross profit here.
 */
class SalesReportController extends Controller
{
    private const DEFAULT_DAYS = 30;

    private const MAX_ROWS = 2000;

    private const MAX_CUSTOMERS = 5000;

    private const FILTERS = ['returns'];

    private const PERIOD_RULES = [
        'days' => ['nullable', 'integer', 'min:1', 'max:366'],
        'from' => ['nullable', 'date'],
        'to' => ['nullable', 'date', 'after_or_equal:from'],
    ];

    public function __construct(
        private readonly TallyCompanyContext $context,
        private readonly TallyProductLookup $products,
        private readonly TallyCustomerGroups $groups,
        private readonly SalesReportBills $bills,
        private readonly OwnSales $ownSales,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('reports.sales'), 403);

        $filters = $request->validate([
            ...self::PERIOD_RULES,
            'filter' => ['nullable', 'string', 'in:'.implode(',', self::FILTERS)],
            'summary_only' => ['nullable', 'boolean'],
            ...SalesReportBills::RULES,
        ]);

        return response()->json($this->report($request->user(), $filters));
    }

    /**
     * The signed-in salesman's own sales and returns, for their dashboard. It
     * needs no permission: whose bills count comes from the Tally ledger their
     * employee record is linked to, never from the request.
     */
    public function mine(Request $request): JsonResponse
    {
        $period = $request->validate(self::PERIOD_RULES);
        $salesmen = $this->ownSales->salesmen($request->user());

        // Without a salesman nothing would narrow the bills.
        $report = $salesmen === []
            ? $this->empty()
            : $this->report($request->user(), [...$period, 'salesman' => $salesmen, 'summary_only' => true]);
        $dates = $report['period'];

        return response()->json([
            'salesmen' => $salesmen,
            'period' => $dates,
            'summary' => $report['summary'],
            'daily' => $report['daily'],
            'voucher_types' => $dates === null ? [] : $this->bills
                ->query((string) $this->context->tallyCompany(), $dates['from'], $dates['to'], ['salesman' => $salesmen])
                ->toBase()->distinct()->orderBy('voucher_type')->pluck('voucher_type'),
        ]);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function report(User $user, array $filters): array
    {
        $company = $this->context->tallyCompany();

        // Users of another company, and every user before Tally first reports, see nothing.
        if ($company === null || ! $this->context->canSee($user)) {
            return $this->empty();
        }

        $to = isset($filters['to']) ? Carbon::parse($filters['to']) : today();
        $from = isset($filters['from'])
            ? Carbon::parse($filters['from'])
            : $to->copy()->subDays(($filters['days'] ?? self::DEFAULT_DAYS) - 1);
        $length = (int) $from->diffInDays($to) + 1;
        $previousTo = $from->copy()->subDay();
        $previousFrom = $previousTo->copy()->subDays($length - 1);

        $this->groups->load($company);
        $bills = fn (Carbon $start, Carbon $end, bool $all = false): Builder => $this->bills
            ->query($company, $start->toDateString(), $end->toDateString(), $all ? [] : $filters);

        $current = $this->totals($bills($from, $to));
        $previous = $this->totals($bills($previousFrom, $previousTo));
        $daily = $this->dailyRows($bills($from, $to));
        $sellingDays = $daily->where('invoices', '>', 0);

        $summary = [
            ...$current,
            'selling_days' => $sellingDays->count(),
            'avg_daily_sales' => $sellingDays->isEmpty() ? 0.0 : round($current['net_sales'] / $sellingDays->count(), 2),
            'best_day' => $sellingDays->sortByDesc('net')->first(),
            'worst_day' => $sellingDays->sortBy('net')->first(),
            'previous' => $previous,
            'sales_change_pct' => $this->change($current['net_sales'], $previous['net_sales']),
            'invoices_change_pct' => $this->change($current['invoices'], $previous['invoices']),
        ];

        $period = [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'days' => $length,
            'previous_from' => $previousFrom->toDateString(),
            'previous_to' => $previousTo->toDateString(),
            'latest_sale' => TallySale::query()->where('company_name', $company)->max('voucher_date'),
        ];

        if ($filters['summary_only'] ?? false) {
            return [...$this->empty(), 'period' => $period, 'summary' => $summary, 'daily' => $daily->values()];
        }

        $products = $this->productRows($company, $from, $to, $this->bills->isNarrowed($filters) ? $bills($from, $to) : null);
        $summary['products_sold'] = $products->where('qty', '>', 0)->count();
        $summary['products_returned'] = $products->where('returned_qty', '>', 0)->count();

        return [
            'period' => $period,
            'summary' => $summary,
            'daily' => $daily->values(),
            'voucher_types' => $this->voucherTypeRows($bills($from, $to), $current['net_sales']),
            'customers' => $this->customerRows($bills($from, $to)),
            'categories' => $this->categoryRows($products),
            'products' => ($filters['filter'] ?? null) === 'returns'
                ? $products->where('returned_qty', '>', 0)->values()->take(self::MAX_ROWS)
                : $products->take(self::MAX_ROWS),
            'options' => $this->options($bills($from, $to, all: true)),
        ];
    }

    /**
     * What the period's bills can be filtered by. A bill made out to the cash
     * ledger is on no customer's account, so it has no salesman.
     *
     * @param  Builder<TallySale>  $bills
     * @return array{voucher_types: list<string>, salesmen: list<string>, customers: list<string>}
     */
    private function options(Builder $bills): array
    {
        $names = fn (string $column): Collection => (clone $bills)->toBase()
            ->whereNotNull($column)->distinct()->orderBy($column)->pluck($column);

        return [
            'voucher_types' => $names('voucher_type')->all(),
            'salesmen' => $names('party_ledger')
                ->filter(fn (string $ledger): bool => $this->groups->isCustomer($ledger))
                ->map(fn (string $ledger): string => $this->groups->holderOf($ledger))
                ->unique()
                ->sortBy(fn (string $name): array => [! $this->groups->isSalesman($name), $name])
                ->values()
                ->all(),
            'customers' => $names('party')->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function empty(): array
    {
        $zero = $this->totalsFrom(collect());

        return [
            'period' => null,
            'summary' => [
                ...$zero, 'selling_days' => 0, 'avg_daily_sales' => 0.0, 'best_day' => null, 'worst_day' => null,
                'previous' => $zero, 'sales_change_pct' => null, 'invoices_change_pct' => null,
                'products_sold' => 0, 'products_returned' => 0,
            ],
            'daily' => [], 'voucher_types' => [], 'customers' => [], 'categories' => [], 'products' => [],
            'options' => ['voucher_types' => [], 'salesmen' => [], 'customers' => []],
        ];
    }

    /**
     * @param  Builder<TallySale>  $bills
     * @return array<string, mixed>
     */
    private function totals(Builder $bills): array
    {
        return $this->totalsFrom($bills->toBase()
            ->selectRaw('kind, count(*) as vouchers, sum(amount) as amount, sum(vat) as vat')
            ->groupBy('kind')
            ->get()
            ->keyBy('kind'));
    }

    /**
     * @param  Collection<string, object>  $byKind
     * @return array{sales: float, returns: float, net_sales: float, vat: float, net_before_vat: float, invoices: int, return_vouchers: int, avg_invoice: float|null}
     */
    private function totalsFrom(Collection $byKind): array
    {
        $sum = fn (string $kind, string $column): float => (float) ($byKind[$kind]->{$column} ?? 0);
        $invoices = (int) $sum(TallySale::KIND_SALE, 'vouchers');
        $net = $sum(TallySale::KIND_SALE, 'amount') - $sum(TallySale::KIND_RETURN, 'amount');
        $vat = $sum(TallySale::KIND_SALE, 'vat') - $sum(TallySale::KIND_RETURN, 'vat');

        return [
            'sales' => round($sum(TallySale::KIND_SALE, 'amount'), 2),
            'returns' => round($sum(TallySale::KIND_RETURN, 'amount'), 2),
            'net_sales' => round($net, 2),
            'vat' => round($vat, 2),
            'net_before_vat' => round($net - $vat, 2),
            'invoices' => $invoices,
            'return_vouchers' => (int) $sum(TallySale::KIND_RETURN, 'vouchers'),
            'avg_invoice' => $invoices > 0 ? round($sum(TallySale::KIND_SALE, 'amount') / $invoices, 2) : null,
        ];
    }

    private function change(float $current, float $previous): ?float
    {
        return $previous > 0 ? round(($current - $previous) / $previous * 100, 1) : null;
    }

    /**
     * One row per day of the period that has a bill.
     *
     * @param  Builder<TallySale>  $bills
     * @return Collection<int, array{date: string, sales: float, returns: float, net: float, invoices: int}>
     */
    private function dailyRows(Builder $bills): Collection
    {
        return $bills->toBase()
            ->selectRaw("voucher_date, sum(case when kind = 'sale' then amount else 0 end) as sales, sum(case when kind = 'return' then amount else 0 end) as returns, sum(case when kind = 'sale' then 1 else 0 end) as invoices")
            ->groupBy('voucher_date')
            ->orderBy('voucher_date')
            ->get()
            ->map(fn (object $row): array => [
                'date' => Carbon::parse($row->voucher_date)->toDateString(),
                'sales' => round((float) $row->sales, 2),
                'returns' => round((float) $row->returns, 2),
                'net' => round((float) $row->sales - (float) $row->returns, 2),
                'invoices' => (int) $row->invoices,
            ]);
    }

    /**
     * Cash and credit invoices and their returns, one row per voucher type.
     *
     * @param  Builder<TallySale>  $bills
     * @return list<array<string, mixed>>
     */
    private function voucherTypeRows(Builder $bills, float $netSales): array
    {
        return $bills->toBase()
            ->selectRaw('voucher_type, kind, count(*) as vouchers, sum(amount) as amount, sum(vat) as vat')
            ->groupBy('voucher_type', 'kind')
            ->orderByDesc('amount')
            ->get()
            ->map(fn (object $row): array => [
                'voucher_type' => $row->voucher_type,
                'kind' => $row->kind,
                'vouchers' => (int) $row->vouchers,
                'amount' => round((float) $row->amount, 2),
                'vat' => round((float) $row->vat, 2),
                'share_pct' => $netSales > 0 && $row->kind === TallySale::KIND_SALE ? round((float) $row->amount / $netSales * 100, 1) : null,
            ])
            ->all();
    }

    /**
     * The biggest customers by net sales. A cash bill names whoever Tally
     * recorded as the buyer.
     *
     * @param  Builder<TallySale>  $bills
     * @return list<array<string, mixed>>
     */
    private function customerRows(Builder $bills): array
    {
        $ledgers = (clone $bills)->toBase()->distinct()->get(['party', 'party_ledger'])->groupBy('party');

        return $bills->toBase()
            ->selectRaw("party, sum(case when kind = 'sale' then 1 else 0 end) as invoices, sum(case when kind = 'sale' then amount else 0 end) as sales, sum(case when kind = 'return' then amount else 0 end) as returns, max(voucher_date) as last_date")
            ->groupBy('party')
            ->orderByRaw("sum(case when kind = 'sale' then amount else -amount end) desc")
            ->limit(self::MAX_CUSTOMERS)
            ->get()
            ->map(fn (object $row): array => [
                'party' => $row->party,
                'salesmen' => $this->salesmenOf($row->party, $ledgers->get((string) $row->party, collect())->pluck('party_ledger')),
                'invoices' => (int) $row->invoices,
                'sales' => round((float) $row->sales, 2),
                'returns' => round((float) $row->returns, 2),
                'net' => round((float) $row->sales - (float) $row->returns, 2),
                'last_date' => Carbon::parse($row->last_date)->toDateString(),
            ])
            ->all();
    }

    /**
     * Whose customer it is, named as in the salesman filter. The customer's own
     * ledger tells it for cash bills too; a buyer without one has nobody.
     *
     * @param  Collection<int, string|null>  $ledgers  The ledgers the customer's bills are on
     * @return list<string>
     */
    private function salesmenOf(?string $party, Collection $ledgers): array
    {
        return $ledgers->prepend($party)
            ->filter(fn (?string $ledger): bool => $ledger !== null && $this->groups->isCustomer($ledger))
            ->map(fn (string $ledger): string => $this->groups->holderOf($ledger))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * One row per product sold or returned in the period, best seller first.
     *
     * @param  Builder<TallySale>|null  $bills  Only these bills' lines (null = all).
     * @return Collection<int, array<string, mixed>>
     */
    private function productRows(string $company, Carbon $from, Carbon $to, ?Builder $bills): Collection
    {
        $rows = TallyStockLine::query()
            ->where('company_name', $company)
            ->whereIn('base_type', TallySale::BASE_TYPES)
            ->whereBetween('voucher_date', [$from->toDateString(), $to->toDateString()])
            ->when($bills, fn (Builder $query, Builder $only) => $query->whereIn('tally_voucher_id', $only->select('tally_voucher_id')))
            ->toBase()
            ->selectRaw("stock_item, max(unit) as unit, sum(case when base_type = 'Sales' then -qty else 0 end) as qty, sum(case when base_type = 'Sales' then amount else 0 end) as sales, sum(case when base_type = 'Sales' then 0 else qty end) as returned_qty, sum(case when base_type = 'Sales' then 0 else amount end) as returns, count(distinct case when base_type = 'Sales' then voucher_date end) as days")
            ->groupBy('stock_item')
            ->get();

        $products = $this->products->byItemName($company, $rows->pluck('stock_item')->all(), ['category.parent']);
        $total = (float) $rows->sum('sales') - (float) $rows->sum('returns');

        return $rows
            ->map(function (object $row) use ($products, $total): array {
                $product = $products->get($row->stock_item);
                $qty = (float) $row->qty;
                $net = (float) $row->sales - (float) $row->returns;

                return [
                    'stock_item' => $row->stock_item,
                    'product' => $product?->only(['id', 'sku', 'part_no', 'name', 'unit']),
                    'category' => $product?->category ? $this->bills->mainCategory($product->category)->only(['id', 'name']) : null,
                    'unit' => $row->unit,
                    'qty' => round($qty, 3),
                    'sales' => round((float) $row->sales, 2),
                    'returned_qty' => round((float) $row->returned_qty, 3),
                    'returns' => round((float) $row->returns, 2),
                    'net' => round($net, 2),
                    'avg_rate' => $qty > 0 ? round((float) $row->sales / $qty, 2) : null,
                    'share_pct' => $total > 0 ? round($net / $total * 100, 1) : null,
                    'days_sold' => (int) $row->days,
                ];
            })
            ->sortByDesc('net')
            ->values();
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $products
     * @return list<array<string, mixed>>
     */
    private function categoryRows(Collection $products): array
    {
        $total = (float) $products->sum('net');

        return $products
            ->groupBy(fn (array $row) => $row['category']['id'] ?? 0)
            ->map(function (Collection $group) use ($total): array {
                $net = (float) $group->sum('net');

                return [
                    'category' => $group->first()['category'],
                    'products' => $group->count(),
                    'sales' => round((float) $group->sum('sales'), 2),
                    'returns' => round((float) $group->sum('returns'), 2),
                    'net' => round($net, 2),
                    'share_pct' => $total > 0 ? round($net / $total * 100, 1) : null,
                ];
            })
            ->sortByDesc('net')
            ->values()
            ->all();
    }
}
