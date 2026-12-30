<?php

namespace App\Modules\Procurement\Services;

use App\Modules\Inventory\Services\PackSizeService;
use App\Modules\Procurement\Models\Product;
use App\Modules\Procurement\Models\ProductCategory;
use Illuminate\Database\Eloquent\Builder;
use Spatie\QueryBuilder\AllowedSort;

/**
 * The orders in which the product list can be read, one per column, each by
 * what the column shows.
 */
class ProductSorts
{
    public function __construct(private readonly PackSizeService $packs) {}

    /**
     * @return list<AllowedSort>
     */
    public function all(): array
    {
        return [
            AllowedSort::field('name'),
            AllowedSort::field('sku'),
            AllowedSort::field('created_at'),
            ListSorts::blanksLast('part_no', "nullif(products.part_no, '')"),
            ListSorts::blanksLast('unit', 'coalesce((select code from units_of_measure where units_of_measure.id = products.default_uom_id), products.unit)'),
            ListSorts::blanksLast('per_unit', 'products.per_unit'),
            ListSorts::blanksLast('weight', 'products.weight'),
            // By the words shown: Import before Local, Active before Inactive.
            AllowedSort::callback('origin', fn (Builder $query, bool $descending) => $query->orderByRaw(
                "case when upper(trim(coalesce(products.part_no, ''))) like ? then 0 else 1 end ".ListSorts::direction($descending),
                [Product::IMPORT_PREFIX.'%'],
            )),
            AllowedSort::callback('is_active', fn (Builder $query, bool $descending) => $query->orderBy('products.is_active', ListSorts::direction(! $descending))),
            AllowedSort::callback('category', fn (Builder $query, bool $descending) => ListSorts::orderBlanksLast(
                $query, ListSorts::lookup('products.category_id', $this->categoryPlaces()), $descending,
            )),
            AllowedSort::callback('pcs_per_unit', fn (Builder $query, bool $descending) => ListSorts::orderBlanksLast(
                $query, ListSorts::lookup('products.id', $this->packSizes()), $descending,
            )),
        ];
    }

    /**
     * Each category's place among the full paths, as "Rice › Basmati".
     *
     * @return array<int, int>
     */
    private function categoryPlaces(): array
    {
        $categories = ProductCategory::query()->get(['id', 'parent_id', 'name'])->keyBy('id');

        $paths = $categories->map(function (ProductCategory $category) use ($categories): string {
            $names = [];
            // Passing each only once also stops a looping parent chain.
            while ($category !== null && ! isset($names[$category->id])) {
                $names[$category->id] = $category->name;
                $category = $categories->get($category->parent_id);
            }

            return implode(' › ', array_reverse($names));
        })->all();

        uasort($paths, strnatcasecmp(...));

        return array_flip(array_keys($paths));
    }

    /**
     * Tally's own pack size, else the one confirmed on the product.
     *
     * @return array<int, int>
     */
    private function packSizes(): array
    {
        return Product::query()->get(['id', 'tally_guid', 'unit', 'pcs_per_unit'])
            ->mapWithKeys(fn (Product $product): array => [$product->id => $this->packs->fixed($product) ?? $product->pcs_per_unit])
            ->filter(fn (?int $size): bool => $size !== null)
            ->all();
    }
}
