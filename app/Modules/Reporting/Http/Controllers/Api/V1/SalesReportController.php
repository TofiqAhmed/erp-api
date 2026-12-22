<?php

namespace App\Modules\Reporting\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Inventory\Services\TallyProductLookup;
use App\Modules\Procurement\Models\ProductCategory;
use App\Modules\TallySync\Models\TallySale;
use App\Modules\TallySync\Models\TallyStockLine;
use App\Modules\TallySync\Services\TallyCompanyContext;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Sales from the Tally invoices and sales returns the Tally sync brings in:
 * by day, voucher type, customer, category and product, compared with the
 * period of the same length right before.
 *
 * Bill totals include VAT, as Tally's do; product and category figures are
 * the item lines' amounts, before VAT. Tally's bills carry no cost of the
 * goods sold, so there is no cost or gross profit here.
 */
class SalesReportController extends Controller
{
    private const DEFAULT_DAYS = 30;

    private const MAX_ROWS = 2000;

    private const MAX_CUSTOMERS = 200;

    private const FILTERS = ['returns'];

    public function __construct(
        private readonly TallyCompanyContext $context,
        private readonly TallyProductLookup $products,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('reports.sales') && $request->user()->canAny(['inventory.view', 'sales.view']), 403);

        $filters = $request->validate([
            'days' => ['nullable', 'integer', 'min:1', 'max:366'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'filter' => ['nullable', 'string', 'in:'.implode(',', self::FILTERS)],
            'summary_only' => ['nullable', 'boolean'],
        ]);

        $company = $this->context->tallyCompany();

        // Users of another company, and every user before Tally first reports, see nothing.
        if ($company === null || ! $this->context->canSee($request->user())) {
            return response()->json($this->empty());
        }

        $to = isset($filters['to']) ? Carbon::parse($filters['to']) : today();
        $from = isset($filters['from'])
            ? Carbon::parse($filters['from'])
            : $to->copy()->subDays(($filters['days'] ?? self::DEFAULT_DAYS) - 1);
        $length = (int) $from->diffInDays($to) + 1;
        $previousTo = $from->copy()->subDay();
        $previousFrom = $previousTo->copy()->subDays($length - 1);

        $bills = fn (Carbon $start, Carbon $end): Builder => TallySale::query()
            ->where('company_name', $company)
            ->whereBetween('voucher_date', [$start->toDateString(), $end->toDateString()]);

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
            return response()->json([...$this->empty(), 'period' => $period, 'summary' => $summary, 'daily' => $daily->values()]);
        }

        $products = $this->productRows($company, $from, $to);
        $summary['products_sold'] = $products->where('qty', '>', 0)->count();
        $summary['products_returned'] = $products->where('returned_qty', '>', 0)->count();

        return response()->json([
            'period' => $period,
            'summary' => $summary,
            'daily' => $daily->values(),
            'voucher_types' => $this->voucherTypeRows($bills($from, $to), $current['net_sales']),
            'customers' => $this->customerRows($bills($from, $to)),
            'categories' => $this->categoryRows($products),
            'products' => ($filters['filter'] ?? null) === 'returns'
                ? $products->where('returned_qty', '>', 0)->values()->take(self::MAX_ROWS)
                : $products->take(self::MAX_ROWS),
        ]);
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
        return $bills->toBase()
            ->selectRaw("party, sum(case when kind = 'sale' then 1 else 0 end) as invoices, sum(case when kind = 'sale' then amount else 0 end) as sales, sum(case when kind = 'return' then amount else 0 end) as returns, max(voucher_date) as last_date")
            ->groupBy('party')
            ->orderByRaw("sum(case when kind = 'sale' then amount else -amount end) desc")
            ->limit(self::MAX_CUSTOMERS)
            ->get()
            ->map(fn (object $row): array => [
                'party' => $row->party,
                'invoices' => (int) $row->invoices,
                'sales' => round((float) $row->sales, 2),
                'returns' => round((float) $row->returns, 2),
                'net' => round((float) $row->sales - (float) $row->returns, 2),
                'last_date' => Carbon::parse($row->last_date)->toDateString(),
            ])
            ->all();
    }

    /**
     * One row per product sold or returned in the period, best seller first.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function productRows(string $company, Carbon $from, Carbon $to): Collection
    {
        $rows = TallyStockLine::query()
            ->where('company_name', $company)
            ->whereIn('base_type', TallySale::BASE_TYPES)
            ->whereBetween('voucher_date', [$from->toDateString(), $to->toDateString()])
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
                    'category' => $product?->category ? $this->mainCategory($product->category)->only(['id', 'name']) : null,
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
     * The top-level category a product's category sits under.
     */
    private function mainCategory(ProductCategory $category): ProductCategory
    {
        $seen = [];

        while ($category->parent_id !== null && $category->parent !== null && ! in_array($category->id, $seen, true)) {
            $seen[] = $category->id;
            $category = $category->parent;
        }

        return $category;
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
