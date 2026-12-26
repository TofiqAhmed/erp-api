<?php

namespace App\Modules\Reporting\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Inventory\Services\TallyProductLookup;
use App\Modules\Inventory\Services\TallyStockBalanceService;
use App\Modules\Procurement\Models\Product;
use App\Modules\Procurement\Models\ProductCategory;
use App\Modules\TallySync\Models\TallySale;
use App\Modules\TallySync\Models\TallyStockLine;
use App\Modules\TallySync\Services\TallyCompanyContext;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Stock health per product from the Tally stock in hand (see
 * TallyStockBalanceService): what is low, out or negative, how fast it
 * sells and how many days the stock left will last.
 *
 * The stock value is worked out from the synced vouchers by each item's own
 * costing method in Tally, with customs and freight in the cost (see
 * TallyStockBalanceService::stockValues). It comes close to Tally's Stock
 * Summary but is not read from it.
 *
 * The period chosen is for what was sold and bought; the stock and its value
 * are as they stood at the end of its last day.
 */
class InventoryReportController extends Controller
{
    private const DEFAULT_DAYS = 30;

    /** Fewer days than this say too little about how fast a product sells. */
    private const MIN_SPEED_DAYS = 30;

    private const MAX_ROWS = 2000;

    private const STOCK_STATUSES = ['OK', 'LOW', 'OUT', 'NEGATIVE'];

    public function __construct(
        private readonly TallyCompanyContext $context,
        private readonly TallyStockBalanceService $balances,
        private readonly TallyProductLookup $products,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('reports.inventory'), 403);

        $filters = $request->validate([
            'status' => ['nullable', 'string', 'in:'.implode(',', self::STOCK_STATUSES)],
            'origin' => ['nullable', 'in:'.Product::ORIGIN_IMPORT.','.Product::ORIGIN_LOCAL],
            'category_id' => ['nullable', 'integer'],
            'threshold' => ['nullable', 'numeric', 'min:0'],
            'summary_only' => ['nullable', 'boolean'],
            'no_cost' => ['nullable', 'boolean'],
            'days' => ['nullable', 'integer', 'min:1', 'max:366'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);

        $company = $this->context->tallyCompany();

        // Users of another company, and every user before Tally first reports, see nothing.
        if ($company === null || ! $this->context->canSee($request->user())) {
            return response()->json(['summary' => $this->summary(collect(), 0.0, 0.0, 0, 0), 'products' => []]);
        }

        $to = isset($filters['to']) ? Carbon::parse($filters['to'])->startOfDay() : today();
        $from = isset($filters['from'])
            ? Carbon::parse($filters['from'])->startOfDay()
            : $to->copy()->subDays(($filters['days'] ?? self::DEFAULT_DAYS) - 1);
        $length = (int) $from->diffInDays($to) + 1;
        $previousTo = $from->copy()->subDay();
        $previousFrom = $previousTo->copy()->subDays($length - 1);
        $threshold = (float) ($filters['threshold'] ?? 10);

        $rows = $this->productRows($company, $from, $to, $threshold)
            ->when($filters['origin'] ?? null, fn (Collection $rows, string $origin) => $rows->filter(fn (array $row) => Product::originOf($row['product']['part_no']) === $origin))
            ->when($filters['category_id'] ?? null, function (Collection $rows, int $categoryId) {
                $ids = array_flip(ProductCategory::subtreeIds([$categoryId]));

                return $rows->filter(fn (array $row) => isset($ids[$row['category']['id'] ?? 0]));
            })
            ->values();

        $summary = $this->summary(
            $rows,
            $this->salesValue($company, $from, $to),
            $this->salesValue($company, $previousFrom, $previousTo),
            $this->purchases($company, $from, $to),
            $this->purchases($company, $previousFrom, $previousTo),
        );

        if ($filters['summary_only'] ?? false) {
            return response()->json(['summary' => $summary, 'products' => []]);
        }

        return response()->json([
            'summary' => $summary,
            // The days the sales and purchases cover, to open their details with.
            'period' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'days' => $length,
                'previous_from' => $previousFrom->toDateString(),
                'previous_to' => $previousTo->toDateString(),
            ],
            'products' => $rows
                ->when($filters['status'] ?? null, fn (Collection $rows, string $status) => $rows->where('status', $status))
                ->when($filters['no_cost'] ?? false, fn (Collection $rows) => $rows->filter(fn (array $row) => $this->lacksCost($row)))
                ->take(self::MAX_ROWS)
                ->values(),
        ]);
    }

    /**
     * Every product that still exists in Tally or still shows stock, worst first.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function productRows(string $company, Carbon $from, Carbon $to, float $threshold): Collection
    {
        $asOf = $to->toDateString();
        $balances = $this->balances->balances($company, $asOf);
        $products = $this->products->byItemName($company, null, ['category.parent']);
        $values = $this->balances->stockValues($company, $asOf, $balances);

        $sold = $this->soldQuantities($company, $from, $to);
        $speedDays = max((int) $from->diffInDays($to) + 1, self::MIN_SPEED_DAYS);
        $speedFrom = $to->copy()->subDays($speedDays - 1);
        $soldForSpeed = $speedFrom->equalTo($from) ? $sold : $this->soldQuantities($company, $speedFrom, $to);

        return $balances
            ->map(function (array $balance, string $item) use ($products, $values, $sold, $soldForSpeed, $speedDays, $threshold): ?array {
                $product = $products->get($item);
                $onHand = $balance['closing'];

                if ($product === null || (! $product->is_active && $onHand == 0)) {
                    return null;
                }

                $soldQty = max((float) ($sold[$item] ?? 0), 0.0);
                $perDay = max((float) ($soldForSpeed[$item] ?? 0), 0.0) / $speedDays;
                $value = $values[$item] ?? null;

                return [
                    'key' => (string) $product->id,
                    'product' => $product->only(['id', 'sku', 'part_no', 'name', 'unit']),
                    'category' => $product->category ? $this->mainCategory($product->category)->only(['id', 'name']) : null,
                    'status' => match (true) {
                        $onHand < 0 => 'NEGATIVE',
                        $onHand == 0.0 => 'OUT',
                        $onHand <= $threshold => 'LOW',
                        default => 'OK',
                    },
                    'on_hand' => round($onHand, 3),
                    'unit' => $balance['unit'] ?? $product->unit,
                    'unit_cost_sar' => $value === null ? null : round($value / $onHand, 4),
                    'stock_value_sar' => round($value ?? 0.0, 2),
                    'sold_recently' => round($soldQty, 3),
                    'days_left' => $perDay > 0 ? round(max($onHand, 0) / $perDay, 1) : null,
                    'last_moved_on' => $balance['last_moved_on'],
                ];
            })
            ->filter()
            ->sortBy(fn (array $row) => [array_search($row['status'], ['NEGATIVE', 'OUT', 'LOW', 'OK'], true), $row['product']['name']])
            ->values();
    }

    /**
     * Net quantity sold per stock item.
     *
     * @return Collection<string, mixed>
     */
    private function soldQuantities(string $company, Carbon $from, Carbon $to): Collection
    {
        return TallyStockLine::query()
            ->where('company_name', $company)
            ->whereIn('base_type', TallySale::BASE_TYPES)
            ->whereBetween('voucher_date', [$from->toDateString(), $to->toDateString()])
            ->groupBy('stock_item')
            ->toBase()
            ->selectRaw('stock_item, -sum(qty) as qty')
            ->pluck('qty', 'stock_item');
    }

    /**
     * Sales less returns, before VAT.
     */
    private function salesValue(string $company, Carbon $from, Carbon $to): float
    {
        return (float) TallyStockLine::query()
            ->where('company_name', $company)
            ->whereIn('base_type', TallySale::BASE_TYPES)
            ->whereBetween('voucher_date', [$from->toDateString(), $to->toDateString()])
            ->toBase()
            ->selectRaw("sum(case when base_type = 'Sales' then amount else -amount end) as net")
            ->value('net');
    }

    /**
     * How many purchase vouchers brought stock in.
     */
    private function purchases(string $company, Carbon $from, Carbon $to): int
    {
        return TallyStockLine::query()
            ->where('company_name', $company)
            ->where('base_type', 'Purchase')
            ->where('qty', '!=', 0)
            ->whereBetween('voucher_date', [$from->toDateString(), $to->toDateString()])
            ->distinct()
            ->count('tally_voucher_id');
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function summary(Collection $rows, float $sales, float $previousSales, int $purchases, int $previousPurchases): array
    {
        return [
            'products' => [
                'total' => $rows->count(),
                'ok' => $rows->where('status', 'OK')->count(),
                'low' => $rows->where('status', 'LOW')->count(),
                'out' => $rows->where('status', 'OUT')->count(),
                'negative' => $rows->where('status', 'NEGATIVE')->count(),
            ],
            'stock_value_sar' => round((float) $rows->sum('stock_value_sar'), 2),
            // On-hand products no cost could be found for, so they add 0 to the value.
            'products_without_cost' => $rows->filter(fn (array $row) => $this->lacksCost($row))->count(),
            'purchases' => ['vouchers' => $purchases, 'previous' => $previousPurchases],
            'sales' => [
                'value' => round($sales, 2),
                'previous' => round($previousSales, 2),
                'change_pct' => $previousSales > 0 ? round(($sales - $previousSales) / $previousSales * 100, 1) : null,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function lacksCost(array $row): bool
    {
        return $row['on_hand'] > 0 && $row['stock_value_sar'] <= 0;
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
}
