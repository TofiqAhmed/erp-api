<?php

namespace App\Modules\Reporting\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Inventory\Services\TallyProductLookup;
use App\Modules\Procurement\Models\Product;
use App\Modules\Reporting\Services\OwnSales;
use App\Modules\Reporting\Services\SalesReportBills;
use App\Modules\TallySync\Models\TallySale;
use App\Modules\TallySync\Models\TallyStockLine;
use App\Modules\TallySync\Services\TallyCompanyContext;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * What a figure of the sales report is made of: its bills, customers or
 * products.
 *
 * As in the report, bills count with VAT. Of one product, category or bill's
 * items only the lines' own amounts count, before VAT.
 */
class SalesReportDetailController extends Controller
{
    private const MAX_BILLS = 500;

    /** What the bills can be sorted by, with the column to sort on. */
    private const BILL_SORTS = [
        'date' => 'voucher_date', 'number' => 'voucher_number', 'type' => 'voucher_type',
        'customer' => 'party', 'qty' => 'line_qty', 'amount' => 'signed_amount',
    ];

    public function __construct(
        private readonly TallyCompanyContext $context,
        private readonly SalesReportBills $bills,
        private readonly TallyProductLookup $products,
        private readonly OwnSales $ownSales,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('reports.sales'), 403);

        return $this->details($request);
    }

    /**
     * The same of the signed-in salesman's own sales, whoever the request names.
     */
    public function mine(Request $request): JsonResponse
    {
        $salesmen = $this->ownSales->salesmen($request->user());
        abort_if($salesmen === [], 403);

        return $this->details($request, $salesmen);
    }

    /**
     * @param  non-empty-list<string>|null  $salesmen  Only these salesmen's bills (null = as the request asks).
     */
    private function details(Request $request, ?array $salesmen = null): JsonResponse
    {
        $filters = $request->validate([
            'view' => ['required', 'string', 'in:bills,customers,products'],
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after_or_equal:from'],
            ...SalesReportBills::RULES,
            'kind' => ['nullable', 'string', 'in:'.TallySale::KIND_SALE.','.TallySale::KIND_RETURN],
            'product' => ['nullable', 'string', 'max:255'],
            'category' => ['nullable', 'integer', 'min:0'],
            'voucher' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:255'],
            'sort' => ['nullable', 'string', 'in:'.implode(',', array_keys(self::BILL_SORTS))],
            'direction' => ['nullable', 'string', 'in:asc,desc'],
        ]);

        if ($salesmen !== null) {
            $filters['salesman'] = $salesmen;
        }

        $company = $this->context->tallyCompany();

        if ($company === null || ! $this->context->canSee($request->user())) {
            return response()->json(['totals' => $this->totals(collect()), 'before_vat' => false, 'rows' => [], 'rows_total' => 0]);
        }

        $from = Carbon::parse($filters['from'])->toDateString();
        $to = Carbon::parse($filters['to'])->toDateString();
        $bills = $this->bills->query($company, $from, $to, $filters)
            ->when($filters['kind'] ?? null, fn (Builder $query, string $kind) => $query->where('kind', $kind))
            ->when($filters['voucher'] ?? null, fn (Builder $query, int|string $id) => $query->where('tally_sales.tally_voucher_id', $id));
        // Bills are found by number or customer; it leaves the products alone.
        if (isset($filters['search']) && $filters['view'] !== 'products') {
            $like = '%'.addcslashes($filters['search'], '\\%_').'%';
            $bills->where(fn (Builder $query) => $query->where('voucher_number', 'like', $like)->orWhere('party', 'like', $like));
        }

        $lines = TallyStockLine::query()
            ->where('company_name', $company)
            ->whereIn('base_type', TallySale::BASE_TYPES)
            ->whereBetween('voucher_date', [$from, $to])
            ->when($filters['kind'] ?? null, fn (Builder $query, string $kind) => $query->where('base_type', TallySale::BASE_TYPES[$kind]))
            ->when($filters['voucher'] ?? null, fn (Builder $query, int|string $id) => $query->where('tally_voucher_id', $id));

        $byLines = isset($filters['product']) || isset($filters['category']);

        if (isset($filters['product'])) {
            $lines->where('stock_item', $filters['product']);
        }

        if (isset($filters['category'])) {
            $this->onlyCategory($lines, $company, (int) $filters['category']);
        }

        if ($byLines) {
            $bills->joinSub(
                (clone $lines)->toBase()->selectRaw('tally_voucher_id as line_voucher_id, sum(amount) as line_amount, sum(abs(qty)) as line_qty')->groupBy('tally_voucher_id'),
                'item_lines',
                'item_lines.line_voucher_id',
                '=',
                'tally_sales.tally_voucher_id',
            );
        }

        $amount = $byLines ? 'line_amount' : 'tally_sales.amount';
        $totals = $this->totals((clone $bills)->toBase()
            ->selectRaw("kind, count(*) as vouchers, sum($amount) as amount")->groupBy('kind')->get()->keyBy('kind'));

        $rows = match ($filters['view']) {
            'bills' => $this->billRows($bills, $amount, $byLines, $filters['sort'] ?? 'date', $filters['direction'] ?? 'desc'),
            'customers' => $this->customerRows($bills, $amount),
            'products' => $this->productRows($company, $this->bills->isNarrowed($filters)
                ? $lines->whereIn('tally_voucher_id', $bills->select('tally_sales.tally_voucher_id'))
                : $lines),
        };

        return response()->json([
            'totals' => $totals,
            'before_vat' => $byLines,
            'rows' => $rows,
            'rows_total' => $filters['view'] === 'bills' ? $totals['invoices'] + $totals['return_vouchers'] : $rows->count(),
        ]);
    }

    /**
     * @param  Collection<string, object>  $byKind
     * @return array{sales: float, returns: float, net: float, invoices: int, return_vouchers: int}
     */
    private function totals(Collection $byKind): array
    {
        $sales = (float) ($byKind[TallySale::KIND_SALE]->amount ?? 0);
        $returns = (float) ($byKind[TallySale::KIND_RETURN]->amount ?? 0);

        return [
            'sales' => round($sales, 2),
            'returns' => round($returns, 2),
            'net' => round($sales - $returns, 2),
            'invoices' => (int) ($byKind[TallySale::KIND_SALE]->vouchers ?? 0),
            'return_vouchers' => (int) ($byKind[TallySale::KIND_RETURN]->vouchers ?? 0),
        ];
    }

    /**
     * Keeps the lines of a main category's items; 0 stands for the items
     * that have none.
     *
     * @param  Builder<TallyStockLine>  $lines
     */
    private function onlyCategory(Builder $lines, string $company, int $category): void
    {
        $categorised = $this->products->byItemName($company, null, ['category.parent'])
            ->filter(fn (Product $product): bool => $product->category !== null);

        if ($category === 0) {
            $lines->whereNotIn('stock_item', $categorised->keys());

            return;
        }

        $lines->whereIn('stock_item', $categorised
            ->filter(fn (Product $product): bool => $this->bills->mainCategory($product->category)->id === $category)
            ->keys());
    }

    /**
     * @param  Builder<TallySale>  $bills
     * @return Collection<int, array<string, mixed>>
     */
    private function billRows(Builder $bills, string $amount, bool $byLines, string $sort, string $direction): Collection
    {
        $qty = $byLines ? 'line_qty' : 'null';

        return (clone $bills)->toBase()
            ->selectRaw("tally_sales.tally_voucher_id, voucher_date, voucher_number, voucher_type, kind, party, items, $qty as line_qty, case when kind = 'sale' then $amount else -$amount end as signed_amount")
            ->orderBy(self::BILL_SORTS[$sort], $direction)
            ->orderByDesc('voucher_date')
            ->orderByDesc('tally_sales.tally_voucher_id')
            ->limit(self::MAX_BILLS)
            ->get()
            ->map(fn (object $row): array => [
                'id' => $row->tally_voucher_id,
                'date' => Carbon::parse($row->voucher_date)->toDateString(),
                'number' => $row->voucher_number,
                'voucher_type' => $row->voucher_type,
                'kind' => $row->kind,
                'customer' => $row->party,
                'items' => (int) $row->items,
                'qty' => $row->line_qty === null ? null : round((float) $row->line_qty, 3),
                'amount' => round((float) $row->signed_amount, 2),
            ]);
    }

    /**
     * @param  Builder<TallySale>  $bills
     * @return Collection<int, array<string, mixed>>
     */
    private function customerRows(Builder $bills, string $amount): Collection
    {
        return (clone $bills)->toBase()
            ->selectRaw("party, sum(case when kind = 'sale' then 1 else 0 end) as invoices, sum(case when kind = 'sale' then $amount else 0 end) as sales, sum(case when kind = 'return' then $amount else 0 end) as returns, max(voucher_date) as last_date")
            ->groupBy('party')
            ->orderByRaw("sum(case when kind = 'sale' then $amount else -$amount end) desc")
            ->get()
            ->map(fn (object $row): array => [
                'party' => $row->party,
                'invoices' => (int) $row->invoices,
                'sales' => round((float) $row->sales, 2),
                'returns' => round((float) $row->returns, 2),
                'net' => round((float) $row->sales - (float) $row->returns, 2),
                'last_date' => Carbon::parse($row->last_date)->toDateString(),
            ]);
    }

    /**
     * @param  Builder<TallyStockLine>  $lines
     * @return Collection<int, array<string, mixed>>
     */
    private function productRows(string $company, Builder $lines): Collection
    {
        $rows = $lines->toBase()
            ->selectRaw("stock_item, max(unit) as unit, sum(case when base_type = 'Sales' then -qty else 0 end) as qty, sum(case when base_type = 'Sales' then amount else 0 end) as sales, sum(case when base_type = 'Sales' then 0 else qty end) as returned_qty, sum(case when base_type = 'Sales' then 0 else amount end) as returns")
            ->groupBy('stock_item')
            ->get();
        $products = $this->products->byItemName($company, $rows->pluck('stock_item')->all());

        return $rows
            ->map(fn (object $row): array => [
                'stock_item' => $row->stock_item,
                'name' => $products->get($row->stock_item)?->name ?? $row->stock_item,
                'part_no' => $products->get($row->stock_item)?->part_no,
                'unit' => $row->unit,
                'qty' => round((float) $row->qty, 3),
                'returned_qty' => round((float) $row->returned_qty, 3),
                'sales' => round((float) $row->sales, 2),
                'returns' => round((float) $row->returns, 2),
                'net' => round((float) $row->sales - (float) $row->returns, 2),
            ])
            ->sortByDesc('net')
            ->values();
    }
}
