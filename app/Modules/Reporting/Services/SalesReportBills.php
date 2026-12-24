<?php

namespace App\Modules\Reporting\Services;

use App\Modules\Procurement\Models\ProductCategory;
use App\Modules\TallySync\Models\TallySale;
use App\Modules\TallySync\Services\TallyCustomerGroups;
use Illuminate\Database\Eloquent\Builder;

/**
 * The bills the sales report and its details are made from: a company's
 * invoices and returns of a period, narrowed to the chosen voucher types,
 * salesmen and customers.
 */
class SalesReportBills
{
    /** @var array<string, list<string>> */
    public const RULES = [
        'voucher_type' => ['nullable', 'array', 'max:50'],
        'voucher_type.*' => ['string', 'max:255'],
        'salesman' => ['nullable', 'array', 'max:100'],
        'salesman.*' => ['string', 'max:255'],
        'customer' => ['nullable', 'array', 'max:200'],
        'customer.*' => ['string', 'max:255'],
    ];

    public function __construct(private readonly TallyCustomerGroups $groups) {}

    /**
     * @param  array<string, mixed>  $filters
     */
    public function isNarrowed(array $filters): bool
    {
        return ! empty($filters['voucher_type']) || ! empty($filters['salesman']) || ! empty($filters['customer']);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<TallySale>
     */
    public function query(string $company, string $from, string $to, array $filters = []): Builder
    {
        return TallySale::query()
            ->where('tally_sales.company_name', $company)
            ->whereBetween('tally_sales.voucher_date', [$from, $to])
            ->when($filters['voucher_type'] ?? null, fn (Builder $query, array $types) => $query->whereIn('tally_sales.voucher_type', $types))
            ->when($filters['customer'] ?? null, fn (Builder $query, array $customers) => $query->whereIn('party', $customers))
            ->when($filters['salesman'] ?? null, fn (Builder $query, array $salesmen) => $query->whereIn('party_ledger', $this->ledgersOf($company, $salesmen)));
    }

    /**
     * The top-level category a product's category sits under.
     */
    public function mainCategory(ProductCategory $category): ProductCategory
    {
        $seen = [];

        while ($category->parent_id !== null && $category->parent !== null && ! in_array($category->id, $seen, true)) {
            $seen[] = $category->id;
            $category = $category->parent;
        }

        return $category;
    }

    /**
     * @param  list<string>  $salesmen
     * @return list<string>
     */
    private function ledgersOf(string $company, array $salesmen): array
    {
        $this->groups->load($company);

        return array_values(array_filter(
            $this->groups->customers(),
            fn (string $ledger): bool => in_array($this->groups->holderOf($ledger), $salesmen, true),
        ));
    }
}
