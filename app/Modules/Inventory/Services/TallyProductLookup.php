<?php

namespace App\Modules\Inventory\Services;

use App\Modules\Procurement\Models\Product;
use App\Modules\TallySync\Models\TallyMaster;
use Illuminate\Support\Collection;

/**
 * Voucher lines name a Tally stock item; the ERP product built from it is
 * the one linked to that item's GUID.
 */
class TallyProductLookup
{
    /**
     * @param  list<string>|null  $itemNames  Only these items (null = all).
     * @param  list<string>  $relations
     * @return Collection<string, Product> by stock item name
     */
    public function byItemName(string $companyName, ?array $itemNames = null, array $relations = []): Collection
    {
        $names = TallyMaster::query()
            ->where('company_name', $companyName)
            ->where('entity', 'stock_item')
            ->when($itemNames !== null, fn ($query) => $query->whereIn('name', $itemNames))
            ->pluck('name', 'guid');

        return Product::query()
            ->whereIn('tally_guid', $names->keys())
            ->with($relations)
            ->get()
            ->keyBy(fn (Product $product): string => $names[$product->tally_guid]);
    }
}
