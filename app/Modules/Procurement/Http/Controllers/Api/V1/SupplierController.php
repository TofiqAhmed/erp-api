<?php

namespace App\Modules\Procurement\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Access\Services\ScopeResolver;
use App\Modules\Procurement\Http\Resources\SupplierResource;
use App\Modules\Procurement\Models\Supplier;
use App\Modules\Procurement\Services\ListSorts;
use App\Modules\TallySync\Services\TallyCompanyContext;
use App\Modules\TallySync\Services\TallyPayables;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\AllowedSort;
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
            ->allowedSorts(...$this->sorts())
            // Settles equals, so no supplier is repeated or missed between pages.
            ->orderBy('name')
            ->orderBy('id')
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
     * The orders in which the list can be read, each by what its column shows.
     *
     * @return list<AllowedSort>
     */
    private function sorts(): array
    {
        return [
            AllowedSort::field('name'),
            AllowedSort::field('code'),
            AllowedSort::field('created_at'),
            ListSorts::blanksLast('tally_group', 'suppliers.tally_group'),
            ListSorts::blanksLast('country_name', 'coalesce(suppliers.country_name, (select name from countries where countries.id = suppliers.country_id))'),
            ListSorts::blanksLast('contact', "coalesce(nullif(suppliers.contact_name, ''), nullif(suppliers.phone, ''), nullif(suppliers.email, ''))"),
            ListSorts::blanksLast('payment_days', 'suppliers.payment_days'),
            // Active before Inactive, as the words read.
            AllowedSort::callback('is_active', fn (Builder $query, bool $descending) => $query->orderBy('suppliers.is_active', ListSorts::direction(! $descending))),
            AllowedSort::callback('balance', function (Builder $query, bool $descending): void {
                $suppliers = Supplier::query()->whereNotNull('tally_guid')->get(['id', 'tally_guid']);
                $this->addBalances($suppliers);
                $balances = $suppliers->pluck('balance', 'id')->reject(fn (?float $balance): bool => $balance === null)->all();

                ListSorts::orderBlanksLast($query, ListSorts::lookup('suppliers.id', $balances), $descending);
            }),
        ];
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
