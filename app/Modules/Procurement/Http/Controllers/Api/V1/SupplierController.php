<?php

namespace App\Modules\Procurement\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Access\Services\ScopeResolver;
use App\Modules\Procurement\Http\Resources\SupplierResource;
use App\Modules\Procurement\Models\Supplier;
use App\Modules\TallySync\Services\TallyCompanyContext;
use App\Modules\TallySync\Services\TallyPayables;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

/**
 * Suppliers come from Tally ledgers (see TallySupplierSyncService) and are only
 * read here: they are added, changed and removed in Tally.
 */
class SupplierController extends Controller
{
    public function __construct(
        private readonly ScopeResolver $scopeResolver,
        private readonly TallyCompanyContext $tally,
        private readonly TallyPayables $payables,
    ) {}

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

        $this->addBalances($suppliers->getCollection());

        return SupplierResource::collection($suppliers)->response();
    }

    public function show(Supplier $supplier): JsonResponse
    {
        $this->authorize('view', $supplier);
        $this->addBalances(collect([$supplier]));

        return (new SupplierResource($supplier->load(['country', 'currency'])))->response();
    }

    /**
     * What is owed to each supplier in Tally today; null without a ledger there.
     *
     * @param  Collection<int, Supplier>  $suppliers
     */
    private function addBalances(Collection $suppliers): void
    {
        $company = $this->tally->tallyCompany();
        $guids = $suppliers->pluck('tally_guid')->filter()->values()->all();
        $balances = $company === null || $guids === [] ? [] : $this->payables->balances($company, $guids);

        $suppliers->each(fn (Supplier $supplier) => $supplier->setAttribute('balance', $balances[$supplier->tally_guid] ?? null));
    }
}
