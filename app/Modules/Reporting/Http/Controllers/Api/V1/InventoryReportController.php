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
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Stock health per product from the Tally stock in hand (see
 * TallyStockBalanceService): what is low, out or negative, how fast it
 * sells and how many days the stock left will last.
 *
 * Tally values most items first-in first-out, which the ERP cannot
 * reproduce, so the stock value here is an estimate at average cost: the
 * opening value plus every purchase, over the opening quantity plus every
 * quantity bought.
 */
class InventoryReportController extends Controller
{
    private const SALES_WINDOW_DAYS = 30;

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
        ]);

        $company = $this->context->tallyCompany();

        // Users of another company, and every user before Tally first reports, see nothing.
        if ($company === null || ! $this->context->canSee($request->user())) {
            return response()->json(['summary' => $this->summary(collect(), 0.0, 0), 'products' => []]);
        }

        $today = today()->toDateString();
        $windowFrom = today()->subDays(self::SALES_WINDOW_DAYS - 1)->toDateString();
        $threshold = (float) ($filters['threshold'] ?? 10);

        $rows = $this->productRows($company, $today, $windowFrom, $threshold)
            ->when($filters['origin'] ?? null, fn (Collection $rows, string $origin) => $rows->filter(fn (array $row) => Product::originOf($row['product']['part_no']) === $origin))
            ->when($filters['category_id'] ?? null, function (Collection $rows, int $categoryId) {
                $ids = array_flip(ProductCategory::subtreeIds([$categoryId]));

                return $rows->filter(fn (array $row) => isset($ids[$row['category']['id'] ?? 0]));
            })
            ->values();

        $salesValue = (float) TallyStockLine::query()
            ->where('company_name', $company)
            ->whereIn('base_type', TallySale::BASE_TYPES)
            ->whereBetween('voucher_date', [$windowFrom, $today])
            ->toBase()
            ->selectRaw("sum(case when base_type = 'Sales' then amount else -amount end) as net")
            ->value('net');

        $purchases = TallyStockLine::query()
            ->where('company_name', $company)
            ->where('base_type', 'Purchase')
            ->whereBetween('voucher_date', [$windowFrom, $today])
            ->distinct()
            ->count('tally_voucher_id');

        $summary = $this->summary($rows, $salesValue, $purchases);

        if ($filters['summary_only'] ?? false) {
            return response()->json(['summary' => $summary, 'products' => []]);
        }

        return response()->json([
            'summary' => $summary,
            // The days the 30-day figures cover, to open their details with.
            'period' => ['from' => $windowFrom, 'to' => $today],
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
    private function productRows(string $company, string $today, string $windowFrom, float $threshold): Collection
    {
        $balances = $this->balances->balances($company, $today);
        $products = $this->products->byItemName($company, null, ['category.parent']);
        $costs = $this->balances->averageCosts($company, $today);

        $sold = TallyStockLine::query()
            ->where('company_name', $company)
            ->whereIn('base_type', TallySale::BASE_TYPES)
            ->whereBetween('voucher_date', [$windowFrom, $today])
            ->groupBy('stock_item')
            ->toBase()
            ->selectRaw('stock_item, -sum(qty) as qty')
            ->pluck('qty', 'stock_item');

        return $balances
            ->map(function (array $balance, string $item) use ($products, $costs, $sold, $threshold): ?array {
                $product = $products->get($item);
                $onHand = $balance['closing'];

                if ($product === null || (! $product->is_active && $onHand == 0)) {
                    return null;
                }

                $soldQty = max((float) ($sold[$item] ?? 0), 0.0);
                $perDay = $soldQty / self::SALES_WINDOW_DAYS;
                $unitCost = $costs[$item] ?? null;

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
                    'unit_cost_sar' => $unitCost === null ? null : round($unitCost, 4),
                    'stock_value_sar' => $unitCost !== null && $onHand > 0 ? round($onHand * $unitCost, 2) : 0.0,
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
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function summary(Collection $rows, float $salesValue, int $purchases): array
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
            'purchases_last_30_days' => $purchases,
            'sales_last_30_days' => ['value' => round($salesValue, 2)],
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
