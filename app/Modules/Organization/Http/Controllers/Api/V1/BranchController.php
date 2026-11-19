<?php

namespace App\Modules\Organization\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Access\Services\ScopeResolver;
use App\Modules\Organization\Http\Requests\StoreBranchRequest;
use App\Modules\Organization\Http\Requests\UpdateBranchRequest;
use App\Modules\Organization\Http\Resources\BranchResource;
use App\Modules\Organization\Models\Branch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

class BranchController extends Controller
{
    public function __construct(private readonly ScopeResolver $scopeResolver) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Branch::class);

        $branchIds = $this->scopeResolver->accessibleBranchIds($request->user());

        $branches = QueryBuilder::for(Branch::class)
            ->with(['company', 'country'])
            ->when($branchIds !== null, fn ($query) => $query->whereIn('id', $branchIds))
            ->allowedFilters('name', 'code', 'city', AllowedFilter::exact('company_id'), AllowedFilter::exact('country_id'))
            ->allowedSorts('name', 'code', 'created_at')
            ->defaultSort('name')
            ->paginate($request->integer('per_page', 50));

        return BranchResource::collection($branches)->response();
    }

    public function show(Branch $branch): JsonResponse
    {
        $this->authorize('view', $branch);

        return (new BranchResource($branch->load(['company', 'country'])))->response();
    }

    public function store(StoreBranchRequest $request): JsonResponse
    {
        $branch = Branch::create($request->validated());

        return (new BranchResource($branch->load(['company', 'country'])))->response()->setStatusCode(201);
    }

    public function update(UpdateBranchRequest $request, Branch $branch): JsonResponse
    {
        $branch->update($request->validated());

        return (new BranchResource($branch->load(['company', 'country'])))->response();
    }

    public function destroy(Branch $branch): JsonResponse
    {
        $this->authorize('delete', $branch);

        $branch->delete();

        return response()->json(status: 204);
    }
}
