<?php

namespace App\Modules\Inventory\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Inventory\Services\TallyStockBalanceService;
use App\Modules\Procurement\Models\Product;
use App\Modules\Procurement\Models\ProductCategory;
use App\Modules\TallySync\Models\TallyMaster;
use App\Modules\TallySync\Services\TallyCompanyContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/**
 * Stock in hand per product, from the Tally opening balances and vouchers
 * (see TallyStockBalanceService). Read only: stock moves in Tally.
 */
class TallyStockController extends Controller
{
    public const STATUS_IN_STOCK = 'in_stock';

    public const STATUS_OUT_OF_STOCK = 'out_of_stock';

    public const STATUS_NEGATIVE = 'negative';

    private const SORTS = ['product', 'category', 'opening', 'inward', 'outward', 'count_adjustment', 'closing', 'last_moved_on', 'status'];

    public function __construct(
        private readonly TallyCompanyContext $context,
        private readonly TallyStockBalanceService $balances,
    ) {}

    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('inventory.view'), 403);
        abort_unless($this->context->canSee($request->user()), 403);

        $input = $request->validate([
            'filter.search' => ['nullable', 'string', 'max:100'],
            'filter.category_id' => ['nullable', 'array'],
            'filter.category_id.*' => ['integer'],
            'filter.status' => ['nullable', 'array'],
            'filter.status.*' => ['in:'.self::STATUS_IN_STOCK.','.self::STATUS_OUT_OF_STOCK.','.self::STATUS_NEGATIVE],
            'filter.as_of' => ['nullable', 'date'],
            'sort' => ['nullable', 'string', Rule::in([...self::SORTS, ...array_map(fn (string $column): string => "-{$column}", self::SORTS)])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:500'],
        ]);
        $filters = $input['filter'] ?? [];

        // Before any Tally company has reported there is simply nothing to list.
        $company = $this->context->tallyCompany() ?? '';
        $asOf = $filters['as_of'] ?? today()->toDateString();
        $balances = $this->balances->balances($company, $asOf);
        $itemNames = TallyMaster::query()->where('company_name', $company)->where('entity', 'stock_item')->pluck('name', 'guid');
        $search = mb_strtolower(trim($filters['search'] ?? ''));

        $rows = Product::query()
            ->whereNotNull('tally_guid')
            ->with('category:id,name')
            ->when($filters['category_id'] ?? null, fn ($query, array $ids) => $query->whereIn('category_id', ProductCategory::subtreeIds($ids)))
            ->orderBy('name')
            ->get(['id', 'name', 'sku', 'part_no', 'unit', 'category_id', 'is_active', 'tally_guid'])
            ->map(function (Product $product) use ($balances, $itemNames): ?array {
                $balance = $balances->get($itemNames[$product->tally_guid] ?? '');

                return $balance === null ? null : [
                    'product' => [
                        'id' => $product->id,
                        'name' => $product->name,
                        'part_no' => $product->part_no,
                        'unit' => $product->unit,
                        'is_active' => $product->is_active,
                        'category' => $product->category?->only(['id', 'name']),
                    ],
                    ...$balance,
                    'unit' => $balance['unit'] ?? $product->unit,
                    'status' => match (true) {
                        $balance['closing'] > 0 => self::STATUS_IN_STOCK,
                        $balance['closing'] < 0 => self::STATUS_NEGATIVE,
                        default => self::STATUS_OUT_OF_STOCK,
                    },
                ];
            })
            ->filter()
            // An item no longer in Tally matters only while it still shows stock.
            ->reject(fn (array $row): bool => ! $row['product']['is_active'] && $row['closing'] == 0)
            ->when($search !== '', fn ($rows) => $rows->filter(fn (array $row): bool => str_contains(mb_strtolower($row['product']['name'].' '.$row['product']['part_no']), $search)));

        $matching = $rows->when($filters['status'] ?? null, fn ($rows, array $statuses) => $rows->whereIn('status', $statuses))->values();
        $matching = $this->sorted($matching, $input['sort'] ?? 'product');
        $perPage = $request->integer('per_page', 15);
        $page = new LengthAwarePaginator($matching->forPage(LengthAwarePaginator::resolveCurrentPage(), $perPage)->values(), $matching->count(), $perPage);

        return response()->json([
            'data' => $page->items(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'as_of' => $asOf,
                // Counted before the status filter, so each figure stays put as statuses are picked.
                'counts' => [
                    self::STATUS_IN_STOCK => $rows->where('status', self::STATUS_IN_STOCK)->count(),
                    self::STATUS_OUT_OF_STOCK => $rows->where('status', self::STATUS_OUT_OF_STOCK)->count(),
                    self::STATUS_NEGATIVE => $rows->where('status', self::STATUS_NEGATIVE)->count(),
                ],
            ],
        ]);
    }

    /**
     * The rows in the order of one column ("-" for descending). They come by
     * name, which stays the order between equals; a blank comes last either way.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return Collection<int, array<string, mixed>>
     */
    private function sorted(Collection $rows, string $sort): Collection
    {
        $descending = str_starts_with($sort, '-');
        $column = ltrim($sort, '-');

        if ($column === 'product') {
            return $descending ? $rows->reverse()->values() : $rows;
        }

        $value = fn (array $row): string|int|float|null => match ($column) {
            'category' => $row['product']['category'] === null ? null : mb_strtolower($row['product']['category']['name']),
            'status' => array_search($row['status'], [self::STATUS_IN_STOCK, self::STATUS_OUT_OF_STOCK, self::STATUS_NEGATIVE], true),
            default => $row[$column],
        };

        return $rows->sort(function (array $a, array $b) use ($value, $descending): int {
            [$left, $right] = [$value($a), $value($b)];

            return match (true) {
                $left === null || $right === null => ($left === null) <=> ($right === null),
                $descending => $right <=> $left,
                default => $left <=> $right,
            };
        })->values();
    }
}
