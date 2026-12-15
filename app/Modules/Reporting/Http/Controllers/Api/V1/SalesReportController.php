<?php

namespace App\Modules\Reporting\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Access\Services\ScopeResolver;
use App\Modules\Inventory\Models\Sale;
use App\Modules\Organization\Models\Branch;
use App\Modules\Procurement\Models\Product;
use App\Modules\Procurement\Models\ProductCategory;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class SalesReportController extends Controller
{
    private const DEFAULT_DAYS = 30;

    private const MAX_ROWS = 2000;

    private const FILTERS = ['loss_making', 'returns'];

    public function __construct(private readonly ScopeResolver $scopeResolver) {}

    /**
     * Sales from Tally's daily uploads: value, cost (Tally's "consumption")
     * and gross profit, by day, branch, category and product.
     *
     * The period ends at the latest uploaded day (which may lag today) and
     * is compared with the period of the same length right before it. A
     * negative value is a sales return; "loss making" means a product whose
     * total gross profit over the period is below zero.
     *
     * Scoped to the user's accessible branches.
     */
    public function __invoke(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('reports.sales') && $request->user()->canAny(['inventory.view', 'sales.view']), 403);

        $filters = $request->validate([
            'days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'branch_id' => ['nullable', 'integer'],
            'filter' => ['nullable', 'string', 'in:'.implode(',', self::FILTERS)],
            'summary_only' => ['nullable', 'boolean'],
        ]);

        $branchIds = $this->scopeResolver->accessibleBranchIds($request->user());

        $scoped = fn (): Builder => Sale::query()
            ->when($branchIds !== null, fn (Builder $q) => $q->whereIn('branch_id', $branchIds))
            ->when($filters['branch_id'] ?? null, fn (Builder $q, $id) => $q->where('branch_id', $id));

        $latest = $scoped()->max('sale_date');

        if ($latest === null) {
            return response()->json($this->empty());
        }

        $to = isset($filters['to']) ? Carbon::parse($filters['to']) : Carbon::parse($latest);
        $from = isset($filters['from'])
            ? Carbon::parse($filters['from'])
            : $to->copy()->subDays(($filters['days'] ?? self::DEFAULT_DAYS) - 1);
        $length = (int) $from->diffInDays($to) + 1;
        $previousTo = $from->copy()->subDay();
        $previousFrom = $previousTo->copy()->subDays($length - 1);

        $inRange = fn (Carbon $start, Carbon $end): Builder => $scoped()
            ->whereDate('sale_date', '>=', $start->toDateString())
            ->whereDate('sale_date', '<=', $end->toDateString());

        $products = $this->productRows($inRange($from, $to));
        $daily = $this->dailyRows($inRange($from, $to));

        $total = fn (Builder $query): array => $this->totals($query);
        $current = $total($inRange($from, $to));
        $previous = $total($inRange($previousFrom, $previousTo));

        $summary = [
            ...$current,
            'uploaded_days' => $daily->count(),
            'avg_daily_sales' => $daily->isEmpty() ? 0.0 : round($current['sales_value'] / $daily->count(), 2),
            'best_day' => $daily->sortByDesc('value')->first(),
            'worst_day' => $daily->sortBy('value')->first(),
            'products_sold' => $products->where('qty', '>', 0)->count(),
            'returns_value' => round((float) $products->sum('returns_value'), 2),
            'loss_making_products' => $products->where('gross_profit', '<', 0)->count(),
            'loss_amount' => round((float) $products->where('gross_profit', '<', 0)->sum('gross_profit'), 2),
            'previous' => $previous,
            'sales_change_pct' => $this->change($current['sales_value'], $previous['sales_value']),
            'gross_profit_change_pct' => $this->change($current['gross_profit'], $previous['gross_profit']),
        ];

        $period = [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'days' => $length,
            'previous_from' => $previousFrom->toDateString(),
            'previous_to' => $previousTo->toDateString(),
            'latest_upload' => Carbon::parse($latest)->toDateString(),
        ];

        if ($filters['summary_only'] ?? false) {
            return response()->json(['period' => $period, 'summary' => $summary, 'daily' => $daily->values(), 'branches' => [], 'categories' => [], 'products' => []]);
        }

        $rows = match ($filters['filter'] ?? null) {
            'loss_making' => $products->where('gross_profit', '<', 0),
            'returns' => $products->where('returns_value', '<', 0),
            default => $products,
        };

        return response()->json([
            'period' => $period,
            'summary' => $summary,
            'daily' => $daily->values(),
            'branches' => $this->branchRows($inRange($from, $to), $current['sales_value']),
            'categories' => $this->categoryRows($products, $current['sales_value']),
            'products' => $rows->take(self::MAX_ROWS)->values(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function empty(): array
    {
        $zero = ['sales_value' => 0.0, 'cost' => 0.0, 'gross_profit' => 0.0, 'gross_profit_pct' => null];

        return [
            'period' => null,
            'summary' => [
                ...$zero, 'uploaded_days' => 0, 'avg_daily_sales' => 0.0, 'best_day' => null, 'worst_day' => null,
                'products_sold' => 0, 'returns_value' => 0.0, 'loss_making_products' => 0, 'loss_amount' => 0.0,
                'previous' => $zero, 'sales_change_pct' => null, 'gross_profit_change_pct' => null,
            ],
            'daily' => [], 'branches' => [], 'categories' => [], 'products' => [],
        ];
    }

    /**
     * @param  Builder<Sale>  $query
     * @return array{sales_value: float, cost: float, gross_profit: float, gross_profit_pct: float|null}
     */
    private function totals(Builder $query): array
    {
        $row = $query->toBase()->selectRaw('SUM(value) as value, SUM(consumption) as cost, SUM(gross_profit) as gross_profit')->first();
        $value = (float) ($row->value ?? 0);
        $profit = (float) ($row->gross_profit ?? 0);

        return [
            'sales_value' => round($value, 2),
            'cost' => round((float) ($row->cost ?? 0), 2),
            'gross_profit' => round($profit, 2),
            'gross_profit_pct' => $value > 0 ? round($profit / $value * 100, 2) : null,
        ];
    }

    private function change(float $current, float $previous): ?float
    {
        return $previous > 0 ? round(($current - $previous) / $previous * 100, 1) : null;
    }

    /**
     * @param  Builder<Sale>  $query
     * @return Collection<int, array<string, mixed>>
     */
    private function dailyRows(Builder $query): Collection
    {
        return $query->toBase()
            ->selectRaw('sale_date, SUM(value) as value, SUM(consumption) as cost, SUM(gross_profit) as gross_profit, COUNT(*) as line_count')
            ->groupBy('sale_date')
            ->orderBy('sale_date')
            ->get()
            ->map(fn (object $row) => [
                'date' => Carbon::parse($row->sale_date)->toDateString(),
                'value' => round((float) $row->value, 2),
                'cost' => round((float) $row->cost, 2),
                'gross_profit' => round((float) $row->gross_profit, 2),
                'lines' => (int) $row->line_count,
            ]);
    }

    /**
     * @param  Builder<Sale>  $query
     * @return array<int, array<string, mixed>>
     */
    private function branchRows(Builder $query, float $total): array
    {
        $branches = Branch::query()->get(['id', 'name', 'code'])->keyBy('id');

        return $query->toBase()
            ->selectRaw('branch_id, SUM(value) as value, SUM(consumption) as cost, SUM(gross_profit) as gross_profit, COUNT(DISTINCT sale_date) as days')
            ->groupBy('branch_id')
            ->orderByDesc('value')
            ->get()
            ->map(fn (object $row) => [
                'branch' => $branches->get($row->branch_id)?->only(['id', 'name', 'code']),
                'value' => round((float) $row->value, 2),
                'cost' => round((float) $row->cost, 2),
                'gross_profit' => round((float) $row->gross_profit, 2),
                'gross_profit_pct' => (float) $row->value > 0 ? round((float) $row->gross_profit / (float) $row->value * 100, 2) : null,
                'share_pct' => $total > 0 ? round((float) $row->value / $total * 100, 1) : null,
                'days' => (int) $row->days,
            ])
            ->values()
            ->all();
    }

    /**
     * One row per product sold in the period, best seller first.
     *
     * @param  Builder<Sale>  $query
     * @return Collection<int, array<string, mixed>>
     */
    private function productRows(Builder $query): Collection
    {
        $rows = $query->toBase()
            ->selectRaw('product_id, SUM(qty) as qty, SUM(value) as value, SUM(consumption) as cost, SUM(gross_profit) as gross_profit, SUM(CASE WHEN value < 0 THEN value ELSE 0 END) as returns_value, COUNT(DISTINCT sale_date) as days')
            ->groupBy('product_id')
            ->get();

        $products = Product::query()->whereKey($rows->pluck('product_id'))->with('category')->get()->keyBy('id');
        $total = (float) $rows->sum('value');

        return $rows
            ->map(function (object $row) use ($products, $total): array {
                $product = $products->get($row->product_id);
                $value = (float) $row->value;
                $qty = (float) $row->qty;

                return [
                    'product' => $product?->only(['id', 'sku', 'part_no', 'name', 'unit']),
                    'category' => $product?->category ? $this->mainCategory($product->category)->only(['id', 'name']) : null,
                    'qty' => round($qty, 3),
                    'value' => round($value, 2),
                    'cost' => round((float) $row->cost, 2),
                    'gross_profit' => round((float) $row->gross_profit, 2),
                    'gross_profit_pct' => $value > 0 ? round((float) $row->gross_profit / $value * 100, 2) : null,
                    'avg_rate' => $qty > 0 ? round($value / $qty, 2) : null,
                    'share_pct' => $total > 0 ? round($value / $total * 100, 1) : null,
                    'returns_value' => round((float) $row->returns_value, 2),
                    'days_sold' => (int) $row->days,
                ];
            })
            ->sortByDesc('value')
            ->values();
    }

    /**
     * The top-level category a product's category sits under.
     */
    private function mainCategory(ProductCategory $category): ProductCategory
    {
        $seen = [];

        while ($category->parent_id !== null && ! in_array($category->id, $seen, true)) {
            $seen[] = $category->id;
            $category = $category->parent ?? $category;

            if ($category->parent_id === null) {
                break;
            }
        }

        return $category;
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $products
     * @return array<int, array<string, mixed>>
     */
    private function categoryRows(Collection $products, float $total): array
    {
        return $products
            ->groupBy(fn (array $row) => $row['category']['id'] ?? 0)
            ->map(function (Collection $group) use ($total): array {
                $value = (float) $group->sum('value');
                $profit = (float) $group->sum('gross_profit');

                return [
                    'category' => $group->first()['category'],
                    'products' => $group->count(),
                    'value' => round($value, 2),
                    'gross_profit' => round($profit, 2),
                    'gross_profit_pct' => $value > 0 ? round($profit / $value * 100, 2) : null,
                    'share_pct' => $total > 0 ? round($value / $total * 100, 1) : null,
                ];
            })
            ->sortByDesc('value')
            ->values()
            ->all();
    }
}
