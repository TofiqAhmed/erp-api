<?php

namespace App\Modules\Inventory\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Access\Services\ScopeResolver;
use App\Modules\Inventory\Http\Resources\StockBatchResource;
use App\Modules\Inventory\Models\StockBatch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

class StockBatchController extends Controller
{
    public function __construct(private readonly ScopeResolver $scopeResolver) {}

    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('inventory.view'), 403);

        $branchIds = $this->scopeResolver->accessibleBranchIds($request->user());
        $hasStatusFilter = array_key_exists('status', $request->input('filter', []));

        $batches = QueryBuilder::for(StockBatch::class)
            ->with(['product', 'warehouse'])
            ->when($branchIds !== null, fn ($query) => $query->whereHas(
                'warehouse',
                fn ($q) => $q->whereIn('branch_id', $branchIds)
            ))
            ->when($request->boolean('near_expiry'), fn ($query) => $query->whereNotNull('expiry_date')->whereDate('expiry_date', '<=', now()->addDays(30)))
            // Defaults to AVAILABLE only, same as before this had a status
            // filter — an explicit filter (e.g. to also see DEPLETED/
            // QUARANTINE) overrides this instead of narrowing further.
            ->when(! $hasStatusFilter, fn ($query) => $query->where('status', 'AVAILABLE'))
            ->allowedFilters(
                'batch_number',
                // Matches the batch number or the product's name, part number
                // or SKU. A comma in the term arrives split into an array.
                AllowedFilter::callback('search', function ($query, $value): void {
                    $like = '%'.addcslashes(implode(',', (array) $value), '%_\\').'%';

                    $query->where(fn ($q) => $q
                        ->where('batch_number', 'like', $like)
                        ->orWhereHas('product', fn ($product) => $product->where(fn ($p) => $p
                            ->where('name', 'like', $like)
                            ->orWhere('part_no', 'like', $like)
                            ->orWhere('sku', 'like', $like))));
                }),
                AllowedFilter::exact('warehouse_id'),
                AllowedFilter::exact('product_id'),
                AllowedFilter::exact('status'),
            )
            ->allowedSorts('expiry_date', 'batch_number', 'created_at')
            ->defaultSort('expiry_date')
            ->paginate($request->integer('per_page', 50));

        return StockBatchResource::collection($batches)->response();
    }
}
