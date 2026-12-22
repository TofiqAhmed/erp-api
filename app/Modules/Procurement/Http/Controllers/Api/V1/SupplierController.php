<?php

namespace App\Modules\Procurement\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Access\Services\ScopeResolver;
use App\Modules\Procurement\Http\Requests\UpdateSupplierRequest;
use App\Modules\Procurement\Http\Resources\SupplierResource;
use App\Modules\Procurement\Models\Supplier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

/**
 * Suppliers come from Tally ledgers (see TallySupplierSyncService), so they
 * are neither created nor deleted here, and only the currency and payment
 * terms can be edited.
 */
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
            ->allowedFilters(
                'name',
                'code',
                AllowedFilter::exact('country_id'),
                AllowedFilter::exact('country_name'),
                AllowedFilter::exact('tally_group'),
                AllowedFilter::exact('is_active'),
            )
            ->allowedSorts('name', 'code', 'country_name', 'created_at')
            ->defaultSort('name')
            ->paginate($request->integer('per_page', 50));

        return SupplierResource::collection($suppliers)->response();
    }

    public function show(Supplier $supplier): JsonResponse
    {
        $this->authorize('view', $supplier);

        return (new SupplierResource($supplier->load(['country', 'currency'])))->response();
    }

    public function update(UpdateSupplierRequest $request, Supplier $supplier): JsonResponse
    {
        $supplier->update($request->validated());

        return (new SupplierResource($supplier->load(['country', 'currency'])))->response();
    }
}
