<?php

namespace App\Modules\Inventory\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Access\Services\ScopeResolver;
use App\Modules\Inventory\Models\Warehouse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WarehouseController extends Controller
{
    public function __construct(private readonly ScopeResolver $scopeResolver) {}

    public function index(Request $request): JsonResponse
    {
        $branchIds = $this->scopeResolver->accessibleBranchIds($request->user());

        $warehouses = Warehouse::query()
            ->with(['branch'])
            ->when($branchIds !== null, fn ($query) => $query->whereIn('branch_id', $branchIds))
            ->orderBy('name')
            ->get();

        return response()->json(['data' => $warehouses]);
    }

    public function store(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('inventory.receive'), 403);

        $data = $request->validate([
            'company_id' => ['required', 'integer', 'exists:companies,id'],
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'name' => ['required', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:255'],
        ]);

        $branchIds = $this->scopeResolver->accessibleBranchIds($request->user());
        abort_if($branchIds !== null && ! in_array($data['branch_id'], $branchIds, true), 403);

        $warehouse = Warehouse::create($data);

        return response()->json(['data' => $warehouse], 201);
    }
}
