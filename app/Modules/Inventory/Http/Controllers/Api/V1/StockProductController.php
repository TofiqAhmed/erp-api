<?php

namespace App\Modules\Inventory\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Access\Services\ScopeResolver;
use App\Modules\Inventory\Http\Resources\StockBatchResource;
use App\Modules\Inventory\Models\StockBatch;
use App\Modules\Inventory\Models\Warehouse;
use App\Modules\Procurement\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StockProductController extends Controller
{
    /**
     * Quarantined stock is held back, so it never counts towards what's on hand.
     */
    private const ON_HAND_SUM = "SUM(CASE WHEN stock_batches.status <> 'QUARANTINE' THEN stock_batches.qty_remaining ELSE 0 END)";

    public function __construct(private readonly ScopeResolver $scopeResolver) {}

    /**
     * One row per product and warehouse, totalled across all its batches —
     * including a negative Tally sync adjustment — with the batches behind it.
     */
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('inventory.view'), 403);

        $branchIds = $this->scopeResolver->accessibleBranchIds($request->user());
        $search = implode(',', (array) $request->input('filter.search', ''));
        $warehouseIds = (array) $request->input('filter.warehouse_id', []);
        $statuses = (array) $request->input('filter.status', []);

        $page = StockBatch::query()
            ->select('stock_batches.product_id', 'stock_batches.warehouse_id')
            ->selectRaw(self::ON_HAND_SUM.' as total_qty')
            ->when($branchIds !== null, fn (Builder $query) => $query->whereIn(
                'stock_batches.warehouse_id',
                Warehouse::query()->select('id')->whereIn('branch_id', $branchIds)
            ))
            ->when($warehouseIds !== [], fn (Builder $query) => $query->whereIn('stock_batches.warehouse_id', $warehouseIds))
            ->when($search !== '', fn (Builder $query) => $this->applySearch($query, $search))
            ->when($statuses !== [], fn (Builder $query) => $this->applyStatuses($query, $statuses))
            ->when($request->boolean('near_expiry'), fn (Builder $query) => $query->havingRaw(
                'SUM(CASE WHEN stock_batches.qty_remaining > 0 AND stock_batches.expiry_date <= ? THEN 1 ELSE 0 END) > 0',
                [now()->addDays(30)->toDateString()]
            ))
            ->groupBy('stock_batches.product_id', 'stock_batches.warehouse_id')
            ->orderBy(Product::query()->select('name')->whereColumn('products.id', 'stock_batches.product_id'))
            ->orderBy('stock_batches.warehouse_id')
            ->paginate($request->integer('per_page', 50));

        // Every batch behind the rows on this page, fetched in one query.
        $batches = StockBatch::query()
            ->whereIn('product_id', $page->getCollection()->pluck('product_id'))
            ->whereIn('warehouse_id', $page->getCollection()->pluck('warehouse_id'))
            ->orderBy('expiry_date')
            ->orderBy('id')
            ->get()
            ->groupBy(fn (StockBatch $batch) => "{$batch->product_id}-{$batch->warehouse_id}");

        $products = Product::query()->whereKey($page->getCollection()->pluck('product_id'))->get()->keyBy('id');
        $warehouses = Warehouse::query()->whereKey($page->getCollection()->pluck('warehouse_id'))->get()->keyBy('id');

        $totalValue = StockBatch::query()
            ->when($branchIds !== null, fn (Builder $query) => $query->whereIn(
                'warehouse_id',
                Warehouse::query()->select('id')->whereIn('branch_id', $branchIds)
            ))
            ->when($warehouseIds !== [], fn (Builder $query) => $query->whereIn('warehouse_id', $warehouseIds))
            ->sum('tally_value');

        return response()->json([
            'data' => $page->getCollection()->map(function (StockBatch $row) use ($batches, $products, $warehouses, $request): array {
                $key = "{$row->product_id}-{$row->warehouse_id}";
                $rowBatches = $batches->get($key, collect());

                $totalQty = round((float) $row->getAttribute('total_qty'), 3);
                $tally = $rowBatches->first(fn (StockBatch $batch) => $batch->tally_rate !== null);

                return [
                    'key' => $key,
                    'total_qty' => $totalQty,
                    // Tally's own figures; stock received since is added at the same rate.
                    'rate' => $tally === null ? null : (float) $tally->tally_rate,
                    'value' => $tally === null ? null : round(
                        (float) $tally->tally_value + ($totalQty - (float) $tally->tally_qty) * (float) $tally->tally_rate,
                        2
                    ),
                    'product' => $products->get($row->product_id)?->only(['id', 'sku', 'part_no', 'name', 'unit']),
                    'warehouse' => $warehouses->get($row->warehouse_id)?->only(['id', 'name', 'city']),
                    'batches' => StockBatchResource::collection($rowBatches)->resolve($request),
                ];
            })->values(),
            'meta' => [
                'total_value' => round((float) $totalValue, 2),
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    /**
     * Matches on the product or on any of its batch numbers, without leaving
     * the other batches out of the total.
     *
     * @param  Builder<StockBatch>  $query
     */
    private function applySearch(Builder $query, string $search): void
    {
        $like = '%'.addcslashes($search, '%_\\').'%';

        $query->where(fn (Builder $match) => $match
            ->whereIn('stock_batches.product_id', Product::query()->select('id')->where(fn (Builder $product) => $product
                ->where('name', 'like', $like)
                ->orWhere('part_no', 'like', $like)
                ->orWhere('sku', 'like', $like)))
            ->orWhereExists(fn ($batch) => $batch->selectRaw('1')
                ->from('stock_batches as matched')
                ->whereColumn('matched.product_id', 'stock_batches.product_id')
                ->whereColumn('matched.warehouse_id', 'stock_batches.warehouse_id')
                ->where('matched.batch_number', 'like', $like)));
    }

    /**
     * AVAILABLE and DEPLETED describe the product's total, QUARANTINE whether
     * it holds any quarantined batch. Several picks widen the result.
     *
     * @param  Builder<StockBatch>  $query
     * @param  array<int, string>  $statuses
     */
    private function applyStatuses(Builder $query, array $statuses): void
    {
        $conditions = array_intersect_key([
            'AVAILABLE' => self::ON_HAND_SUM.' > 0',
            'DEPLETED' => self::ON_HAND_SUM.' <= 0',
            'QUARANTINE' => "SUM(CASE WHEN stock_batches.status = 'QUARANTINE' THEN 1 ELSE 0 END) > 0",
        ], array_flip($statuses));

        if ($conditions !== []) {
            $query->havingRaw('('.implode(' OR ', $conditions).')');
        }
    }
}
