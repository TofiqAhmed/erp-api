<?php

namespace App\Modules\Procurement\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Access\Services\ScopeResolver;
use App\Modules\Procurement\Http\Requests\StoreSupplierRequest;
use App\Modules\Procurement\Http\Requests\UpdateSupplierRequest;
use App\Modules\Procurement\Http\Resources\SupplierResource;
use App\Modules\Procurement\Models\Supplier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

class SupplierController extends Controller
{
    public function __construct(private readonly ScopeResolver $scopeResolver) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Supplier::class);

        $companyIds = $this->scopeResolver->accessibleCompanyIds($request->user());

        $suppliers = QueryBuilder::for(Supplier::class)
            ->with(['country', 'currency'])
            ->when(
                $companyIds !== null,
                fn ($query) => $query->where(fn ($q) => $q->whereIn('company_id', $companyIds)->orWhereNull('company_id'))
            )
            ->allowedFilters('name', 'code', AllowedFilter::exact('country_id'), AllowedFilter::exact('is_active'))
            ->allowedSorts('name', 'code', 'created_at')
            ->defaultSort('name')
            ->paginate($request->integer('per_page', 50));

        return SupplierResource::collection($suppliers)->response();
    }

    public function show(Supplier $supplier): JsonResponse
    {
        $this->authorize('view', $supplier);

        return (new SupplierResource($supplier->load(['country', 'currency'])))->response();
    }

    public function store(StoreSupplierRequest $request): JsonResponse
    {
        $supplier = Supplier::create($request->validated());

        return (new SupplierResource($supplier->load(['country', 'currency'])))->response()->setStatusCode(201);
    }

    public function update(UpdateSupplierRequest $request, Supplier $supplier): JsonResponse
    {
        $supplier->update($request->validated());

        return (new SupplierResource($supplier->load(['country', 'currency'])))->response();
    }

    public function destroy(Supplier $supplier): JsonResponse
    {
        $this->authorize('delete', $supplier);

        $supplier->delete();

        return response()->json(status: 204);
    }
}
