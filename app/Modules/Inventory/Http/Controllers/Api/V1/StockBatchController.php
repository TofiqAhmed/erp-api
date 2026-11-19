<?php

namespace App\Modules\Inventory\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Access\Services\ScopeResolver;
use App\Modules\Inventory\Http\Resources\StockBatchResource;
use App\Modules\Inventory\Models\StockBatch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StockBatchController extends Controller
{
    public function __construct(private readonly ScopeResolver $scopeResolver) {}

    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('inventory.view'), 403);

        $branchIds = $this->scopeResolver->accessibleBranchIds($request->user());

        $batches = StockBatch::query()
            ->with(['product', 'warehouse'])
            ->when($branchIds !== null, fn ($query) => $query->whereHas(
                'warehouse',
                fn ($q) => $q->whereIn('branch_id', $branchIds)
            ))
            ->when($request->integer('warehouse_id'), fn ($query, $id) => $query->where('warehouse_id', $id))
            ->when($request->integer('product_id'), fn ($query, $id) => $query->where('product_id', $id))
            ->when($request->boolean('near_expiry'), fn ($query) => $query->whereNotNull('expiry_date')->whereDate('expiry_date', '<=', now()->addDays(30)))
            ->where('status', 'AVAILABLE')
            ->orderBy('expiry_date')
            ->get();

        return StockBatchResource::collection($batches)->response();
    }
}
