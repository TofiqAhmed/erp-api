<?php

namespace App\Modules\Reporting\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Access\Services\ScopeResolver;
use App\Modules\Inventory\Models\Sale;
use App\Modules\Inventory\Models\SaleImport;
use App\Modules\Inventory\Models\StockBatch;
use App\Modules\Inventory\Models\StockReceipt;
use App\Modules\Inventory\Models\Warehouse;
use App\Modules\Procurement\Models\Product;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class InventoryReportController extends Controller
{
    private const SALES_WINDOW_DAYS = 30;

    private const MAX_ROWS = 2000;

    /**
     * How far back to look for an item's cost in Tally's sales export, which is
     * the only place a per-unit cost exists (stock-summary syncs carry none).
     */
    private const COST_LOOKBACK_DAYS = 180;

    private const STOCK_STATUSES = ['OK', 'LOW', 'OUT', 'NEGATIVE'];

    public function __construct(private readonly ScopeResolver $scopeResolver) {}

    /**
     * Stock health per product and warehouse, plus the batches behind it.
     * Quarantined stock is held back, so it never counts as on hand.
     *
     * Scoped to the user's accessible branches through their warehouses.
     */
    public function __invoke(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('reports.inventory') && $request->user()->can('inventory.view'), 403);

        $filters = $request->validate([
            'status' => ['nullable', 'string', 'in:'.implode(',', self::STOCK_STATUSES)],
            'origin' => ['nullable', 'in:'.Product::ORIGIN_IMPORT.','.Product::ORIGIN_LOCAL],
            'branch_id' => ['nullable', 'integer'],
            'warehouse_id' => ['nullable', 'integer'],
            'threshold' => ['nullable', 'numeric', 'min:0'],
            'summary_only' => ['nullable', 'boolean'],
            'no_cost' => ['nullable', 'boolean'],
        ]);

        $threshold = (float) ($filters['threshold'] ?? 10);
        $branchIds = $this->scopeResolver->accessibleBranchIds($request->user());

        $warehouses = Warehouse::query()
            ->when($branchIds !== null, fn ($q) => $q->whereIn('branch_id', $branchIds))
            ->when($filters['branch_id'] ?? null, fn ($q, $id) => $q->where('branch_id', $id))
            ->when($filters['warehouse_id'] ?? null, fn ($q, $id) => $q->whereKey($id))
            ->with('branch:id,name,code')
            ->get()
            ->keyBy('id');

        $batches = StockBatch::query()
            ->whereIn('warehouse_id', $warehouses->keys())
            ->with('product:id,sku,part_no,name,unit')
            ->get()
            ->when($filters['origin'] ?? null, fn ($all, $origin) => $all->filter(fn (StockBatch $batch) => Product::originOf($batch->product?->part_no) === $origin));

        $sales = $this->salesWindow($warehouses->pluck('branch_id')->unique()->all());

        $rows = $this->productRows($batches, $warehouses, $sales, $threshold);

        $summary = $this->summary($rows, $warehouses, $sales);

        if ($filters['summary_only'] ?? false) {
            return response()->json(['summary' => $summary, 'products' => [], 'batches' => []]);
        }

        $batchRows = $batches->filter(fn (StockBatch $batch) => (float) $batch->qty_remaining !== 0.0);

        if ($filters['status'] ?? null) {
            $rows = $rows->where('status', $filters['status'])->values();
        }

        // On-hand products no cost could be found for, as counted in the summary.
        if ($filters['no_cost'] ?? false) {
            $rows = $rows->filter(fn (array $row) => $this->lacksCost($row))->values();
        }

        $rowKeys = $rows->pluck('key')->flip();
        $batchRows = $batchRows->filter(fn (StockBatch $batch) => $rowKeys->has("{$batch->product_id}-{$batch->warehouse_id}"));

        return response()->json([
            'summary' => $summary,
            'products' => $rows->take(self::MAX_ROWS)->values(),
            'batches' => $batchRows
                ->sortBy(fn (StockBatch $batch) => $batch->batch_number)
                ->take(self::MAX_ROWS)
                ->map(fn (StockBatch $batch) => $this->batchRow($batch, $warehouses, $sales))
                ->values(),
        ]);
    }

    /**
     * Quantity sold per branch and product over the last 30 uploaded days,
     * anchored to each branch's latest sales upload (which may lag today).
     *
     * @param  array<int, int>  $branchIds
     * @return array{perDay: array<int, float>, sold: array<string, float>, cost: array<string, float>, value: float, gross_profit: float}
     */
    private function salesWindow(array $branchIds): array
    {
        $sold = [];
        $cost = [];
        $perDay = [];
        $value = 0.0;
        $grossProfit = 0.0;

        foreach ($branchIds as $branchId) {
            $latest = SaleImport::query()->where('branch_id', $branchId)->max('sale_date');

            if ($latest === null) {
                continue;
            }

            $from = Carbon::parse($latest)->subDays(self::SALES_WINDOW_DAYS - 1)->toDateString();
            $perDay[$branchId] = (float) SaleImport::query()->where('branch_id', $branchId)->whereDate('sale_date', '>=', $from)->count();

            $query = Sale::query()->where('branch_id', $branchId)->whereDate('sale_date', '>=', $from);

            foreach ((clone $query)->groupBy('product_id')->selectRaw('product_id, SUM(qty) as qty')->toBase()->get() as $row) {
                $sold["{$branchId}-{$row->product_id}"] = (float) $row->qty;
            }

            // Average cost per unit: Tally's "consumption" is the cost of the
            // goods sold, so consumption / quantity is what each unit cost.
            $costFrom = Carbon::parse($latest)->subDays(self::COST_LOOKBACK_DAYS - 1)->toDateString();
            $costRows = Sale::query()->where('branch_id', $branchId)->whereDate('sale_date', '>=', $costFrom)
                ->where('qty', '>', 0)->where('consumption', '>', 0)
                ->groupBy('product_id')->selectRaw('product_id, SUM(consumption) as consumption, SUM(qty) as qty')->toBase()->get();

            foreach ($costRows as $row) {
                $cost["{$branchId}-{$row->product_id}"] = (float) $row->consumption / (float) $row->qty;
            }

            $totals = $query->toBase()->selectRaw('SUM(value) as value, SUM(gross_profit) as gross_profit')->first();
            $value += (float) ($totals->value ?? 0);
            $grossProfit += (float) ($totals->gross_profit ?? 0);
        }

        return ['perDay' => $perDay, 'sold' => $sold, 'cost' => $cost, 'value' => $value, 'gross_profit' => $grossProfit];
    }

    /**
     * @param  Collection<int, StockBatch>  $batches
     * @param  Collection<int, Warehouse>  $warehouses
     * @param  array{perDay: array<int, float>, sold: array<string, float>, cost: array<string, float>, value: float, gross_profit: float}  $sales
     * @return Collection<int, array<string, mixed>>
     */
    private function productRows(Collection $batches, Collection $warehouses, array $sales, float $threshold): Collection
    {
        // Branch-wide on-hand per product, so days of cover reflects all of a
        // branch's warehouses against that branch's sales.
        $branchOnHand = $batches
            ->where('status', '!=', 'QUARANTINE')
            ->groupBy(fn (StockBatch $batch) => $warehouses[$batch->warehouse_id]->branch_id.'-'.$batch->product_id)
            ->map(fn (Collection $group) => (float) $group->sum('qty_remaining'));

        return $batches
            ->groupBy(fn (StockBatch $batch) => "{$batch->product_id}-{$batch->warehouse_id}")
            ->map(function (Collection $group, string $key) use ($warehouses, $sales, $threshold, $branchOnHand): array {
                /** @var StockBatch $first */
                $first = $group->first();
                $warehouse = $warehouses[$first->warehouse_id];
                $branchId = $warehouse->branch_id;
                $active = $group->where('status', '!=', 'QUARANTINE');
                $onHand = round((float) $active->sum('qty_remaining'), 3);

                $status = match (true) {
                    $onHand < 0 => 'NEGATIVE',
                    $onHand == 0.0 => 'OUT',
                    $onHand <= $threshold => 'LOW',
                    default => 'OK',
                };

                $soldQty = $sales['sold']["{$branchId}-{$first->product_id}"] ?? 0.0;
                $days = $sales['perDay'][$branchId] ?? 0.0;
                $perDay = $days > 0 ? $soldQty / $days : 0.0;
                $branchStock = $branchOnHand["{$branchId}-{$first->product_id}"] ?? 0.0;
                $estimatedCost = $sales['cost']["{$branchId}-{$first->product_id}"] ?? null;

                return [
                    'key' => $key,
                    'product' => $first->product?->only(['id', 'sku', 'part_no', 'name', 'unit']),
                    'warehouse' => $warehouse->only(['id', 'name', 'city']),
                    'branch' => $warehouse->branch?->only(['id', 'name', 'code']),
                    'status' => $status,
                    'on_hand' => $onHand,
                    'unit_cost_sar' => $estimatedCost === null ? null : round($estimatedCost, 4),
                    'stock_value_sar' => $this->stockValue($group, $active, $onHand, $estimatedCost),
                    'batches_count' => $group->where('qty_remaining', '!=', 0)->count(),
                    'sold_recently' => round($soldQty, 3),
                    'days_left' => $perDay > 0 ? round(max($branchStock, 0) / $perDay, 1) : null,
                ];
            })
            ->sortBy(fn (array $row) => [array_search($row['status'], ['NEGATIVE', 'OUT', 'LOW', 'OK'], true), $row['product']['name'] ?? ''])
            ->values();
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @param  Collection<int, Warehouse>  $warehouses
     * @param  array{perDay: array<int, float>, sold: array<string, float>, cost: array<string, float>, value: float, gross_profit: float}  $sales
     * @return array<string, mixed>
     */
    private function summary(Collection $rows, Collection $warehouses, array $sales): array
    {
        return [
            'warehouses' => $warehouses->count(),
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
            'received_last_30_days' => StockReceipt::query()
                ->whereIn('warehouse_id', $warehouses->keys())
                ->whereDate('received_date', '>=', today()->subDays(30))
                ->count(),
            'sales_last_30_days' => [
                'value' => round($sales['value'], 2),
                'gross_profit' => round($sales['gross_profit'], 2),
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
     * Same basis as the Inventory page: Tally's own closing value (negative
     * stock included), plus stock received since at Tally's rate. Items Tally
     * never reported are valued from the batch cost, else the sales cost.
     *
     * @param  Collection<int, StockBatch>  $group
     * @param  Collection<int, StockBatch>  $active
     */
    private function stockValue(Collection $group, Collection $active, float $onHand, ?float $estimatedCost): float
    {
        $tally = $group->first(fn (StockBatch $batch) => $batch->tally_rate !== null);

        if ($tally !== null) {
            return round((float) $tally->tally_value + ($onHand - (float) $tally->tally_qty) * (float) $tally->tally_rate, 2);
        }

        return round((float) $active->where('qty_remaining', '>', 0)->sum(fn (StockBatch $b) => (float) $b->qty_remaining * $this->unitCost($b, $estimatedCost)), 2);
    }

    /**
     * The batch's own recorded cost, else the item's average cost from sales.
     */
    private function unitCost(StockBatch $batch, ?float $estimatedCost): float
    {
        return $batch->unit_cost_sar !== null ? (float) $batch->unit_cost_sar : (float) $estimatedCost;
    }

    /**
     * @param  Collection<int, Warehouse>  $warehouses
     * @param  array{perDay: array<int, float>, sold: array<string, float>, cost: array<string, float>, value: float, gross_profit: float}  $sales
     * @return array<string, mixed>
     */
    private function batchRow(StockBatch $batch, Collection $warehouses, array $sales): array
    {
        $warehouse = $warehouses[$batch->warehouse_id];
        $unitCost = $this->unitCost($batch, $sales['cost']["{$warehouse->branch_id}-{$batch->product_id}"] ?? null);

        return [
            'id' => $batch->id,
            'batch_number' => $batch->batch_number,
            'product' => $batch->product?->only(['id', 'sku', 'part_no', 'name', 'unit']),
            'warehouse' => $warehouse->only(['id', 'name', 'city']),
            'branch' => $warehouse->branch?->only(['id', 'name', 'code']),
            'status' => $batch->status,
            'qty_received' => (float) $batch->qty_received,
            'qty_remaining' => (float) $batch->qty_remaining,
            'unit_cost_sar' => $unitCost > 0 ? round($unitCost, 4) : null,
            'value_sar' => $unitCost > 0 && (float) $batch->qty_remaining > 0 ? round((float) $batch->qty_remaining * $unitCost, 2) : null,
        ];
    }
}
