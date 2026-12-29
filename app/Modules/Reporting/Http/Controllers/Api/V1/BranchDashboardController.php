<?php

namespace App\Modules\Reporting\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Inventory\Models\Sale;
use App\Modules\Inventory\Models\SaleImport;
use App\Modules\Inventory\Models\StockBatch;
use App\Modules\Inventory\Models\Warehouse;
use App\Modules\Procurement\Models\Product;
use App\Modules\TallySync\Models\TallySale;
use App\Modules\TallySync\Services\TallyCompanyContext;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class BranchDashboardController extends Controller
{
    private const SALES_WINDOW_DAYS = 30;

    private const SALES_DAYS = 14;

    private const MAX_ROWS = 2000;

    public function __construct(private readonly TallyCompanyContext $context) {}

    /**
     * Stock health for the user's own branch, and the daily sales from Tally.
     */
    public function __invoke(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('inventory.view'), 403);

        $branchId = $request->user()->branch_id;
        abort_if($branchId === null, 422, 'Your account is not assigned to a branch.');

        $threshold = (float) ($request->validate(['threshold' => ['nullable', 'numeric', 'min:0']])['threshold'] ?? 10);
        $stock = $this->stockByProduct($branchId);
        $low = $stock->filter(fn (float $qty) => $qty <= $threshold);

        return response()->json([
            'threshold' => $threshold,
            'counts' => [
                'products' => $stock->count(),
                'low' => $low->filter(fn (float $qty) => $qty > 0)->count(),
                'out' => $low->filter(fn (float $qty) => $qty <= 0)->count(),
            ],
            'low_stock' => $this->describe($branchId, $low),
            'daily_sales' => $this->dailySales($request->user()),
            'product_origins' => $this->productOrigins(),
        ]);
    }

    /**
     * Active catalogue products split into import and local by part number.
     *
     * @return array{import: int, local: int}
     */
    private function productOrigins(): array
    {
        $total = Product::query()->where('is_active', true)->count();
        $import = Product::query()->where('is_active', true)->origin(Product::ORIGIN_IMPORT)->count();

        return ['import' => $import, 'local' => $total - $import];
    }

    /**
     * On-hand quantity of every product the branch has a stock record for,
     * across all its batches except quarantined ones.
     *
     * @return Collection<int, float> keyed by product id
     */
    private function stockByProduct(int $branchId): Collection
    {
        return StockBatch::query()
            ->whereIn('warehouse_id', Warehouse::query()->select('id')->where('branch_id', $branchId))
            ->groupBy('product_id')
            ->selectRaw("product_id, SUM(CASE WHEN status <> 'QUARANTINE' THEN qty_remaining ELSE 0 END) as qty")
            ->toBase()
            ->get()
            ->mapWithKeys(fn (object $row) => [$row->product_id => round((float) $row->qty, 3)]);
    }

    /**
     * Low products, most urgent first: those still selling, ordered by how few
     * days their stock will last, then the rest.
     *
     * @param  Collection<int, float>  $low
     * @return array<int, array<string, mixed>>
     */
    private function describe(int $branchId, Collection $low): array
    {
        // The window ends at the latest uploaded day, which may lag behind today.
        $latest = SaleImport::query()->where('branch_id', $branchId)->max('sale_date');
        $from = $latest === null ? null : Carbon::parse($latest)->subDays(self::SALES_WINDOW_DAYS - 1)->toDateString();
        $uploadedDays = $from === null ? 0 : SaleImport::query()->where('branch_id', $branchId)->whereDate('sale_date', '>=', $from)->count();

        $sold = $from === null ? collect() : Sale::query()
            ->where('branch_id', $branchId)
            ->whereDate('sale_date', '>=', $from)
            ->groupBy('product_id')
            ->selectRaw('product_id, SUM(qty) as qty')
            ->toBase()
            ->get()
            ->pluck('qty', 'product_id');

        $products = Product::query()->whereKey($low->keys())->get(['id', 'name', 'part_no', 'unit'])->keyBy('id');

        return $low->map(function (float $qty, int $productId) use ($products, $sold, $uploadedDays): array {
            $soldQty = (float) ($sold[$productId] ?? 0);
            $perDay = $uploadedDays > 0 ? $soldQty / $uploadedDays : 0.0;

            return [
                'id' => $productId,
                'name' => $products->get($productId)?->name,
                'part_no' => $products->get($productId)?->part_no,
                'unit' => $products->get($productId)?->unit,
                'stock' => $qty,
                'sold_recently' => round($soldQty, 3),
                'days_left' => $perDay > 0 ? round(max($qty, 0) / $perDay, 1) : null,
            ];
        })
            ->sortBy([
                fn (array $a, array $b) => ($a['days_left'] === null) <=> ($b['days_left'] === null),
                fn (array $a, array $b) => $a['days_left'] <=> $b['days_left'],
                fn (array $a, array $b) => $b['sold_recently'] <=> $a['sold_recently'],
                fn (array $a, array $b) => $a['stock'] <=> $b['stock'],
            ])
            ->take(self::MAX_ROWS)
            ->values()
            ->all();
    }

    /**
     * Net sales (invoices less returns, VAT included, as in the Sales report)
     * of the last days that have a bill in Tally, oldest first. Null for those
     * who may not see sales figures.
     *
     * @return array<int, array{date: string, value: float}>|null
     */
    private function dailySales(User $user): ?array
    {
        if (! $user->can('reports.sales')) {
            return null;
        }

        $company = $this->context->tallyCompany();

        if ($company === null || ! $this->context->canSee($user)) {
            return [];
        }

        return TallySale::query()
            ->where('company_name', $company)
            ->whereDate('voucher_date', '<=', today())
            ->toBase()
            ->selectRaw('voucher_date, sum(case when kind = ? then -amount else amount end) as net', [TallySale::KIND_RETURN])
            ->groupBy('voucher_date')
            ->orderByDesc('voucher_date')
            ->limit(self::SALES_DAYS)
            ->get()
            ->reverse()
            ->map(fn (object $row): array => [
                'date' => Carbon::parse($row->voucher_date)->toDateString(),
                'value' => round((float) $row->net, 2),
            ])
            ->values()
            ->all();
    }
}
