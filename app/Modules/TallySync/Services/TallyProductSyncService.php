<?php

namespace App\Modules\TallySync\Services;

use App\Modules\Procurement\Models\Product;
use App\Modules\Procurement\Models\ProductCategory;
use App\Modules\TallySync\Models\TallyMaster;
use Illuminate\Support\Collection;

/**
 * Keeps ERP products in step with Tally stock items.
 *
 * An item is matched to an existing product by its Tally GUID once linked,
 * and the first time by name (a trailing "(part number)" is ignored on both
 * sides, since the ERP keeps the part number in its own column). Nothing is
 * created and nothing is deleted: an item with no matching product is only
 * reported, and an item removed from Tally makes its product inactive.
 */
class TallyProductSyncService
{
    /**
     * @param  list<string>|null  $guids  Limit to these stock items (null = all)
     * @return array{matched: int, linked: int, changed: int, deactivated: int, reactivated: int, unmatched: list<string>, ambiguous: list<string>, changes: list<string>}
     */
    public function sync(string $companyName, bool $commit, ?array $guids = null): array
    {
        $items = TallyMaster::query()
            ->where('company_name', $companyName)
            ->where('entity', 'stock_item')
            ->when($guids !== null, fn ($query) => $query->whereIn('guid', $guids))
            ->get();

        $byGuid = Product::query()->whereNotNull('tally_guid')->get()->keyBy('tally_guid');

        // Names that exactly one unlinked product carries; a name shared by
        // several products cannot be matched safely.
        $byName = Product::query()->whereNull('tally_guid')->get()->groupBy(fn (Product $product) => $this->key($product->name));

        $categories = ProductCategory::query()
            ->orderByRaw('parent_id IS NULL')
            ->pluck('id', 'name')
            ->mapWithKeys(fn (int $id, string $name) => [$this->key($name) => $id]);

        $result = ['matched' => 0, 'linked' => 0, 'changed' => 0, 'deactivated' => 0, 'reactivated' => 0, 'unmatched' => [], 'ambiguous' => [], 'changes' => []];
        $taken = [];

        foreach ($items as $item) {
            $product = $byGuid->get($item->guid);

            if ($product === null) {
                $candidates = $this->candidates($byName, $item->name, $taken);

                if ($candidates->count() > 1) {
                    $result['ambiguous'][] = $item->name;

                    continue;
                }

                $product = $candidates->first();

                if ($product === null) {
                    $result['unmatched'][] = $item->name;

                    continue;
                }

                $taken[$product->id] = true;
                $product->tally_guid = $item->guid;
                $result['linked']++;
            }

            $result['matched']++;
            $this->apply($product, $item, $categories, $result);

            if ($commit && $product->isDirty()) {
                $product->save();
            }
        }

        return $result;
    }

    /**
     * @param  Collection<string, Collection<int, Product>>  $byName
     * @param  array<int, true>  $taken
     * @return Collection<int, Product>
     */
    private function candidates(Collection $byName, string $tallyName, array $taken): Collection
    {
        return ($byName->get($this->key($tallyName)) ?? collect())
            ->reject(fn (Product $product) => isset($taken[$product->id]))
            ->values();
    }

    /**
     * @param  Collection<string, int>  $categories
     * @param  array<string, mixed>  $result
     */
    private function apply(Product $product, TallyMaster $item, Collection $categories, array &$result): void
    {
        $name = trim((string) preg_replace('/\s+/', ' ', $item->name));
        $unit = trim((string) ($item->payload['baseunits'] ?? ''));
        $categoryId = $categories->get($this->key((string) $item->parent));
        $active = ! $item->deleted_in_tally;

        $product->name = $name;

        if ($unit !== '' && strcasecmp($unit, 'Not Applicable') !== 0) {
            $product->unit = $unit;
        }

        if ($categoryId !== null) {
            $product->category_id = $categoryId;
        }

        if ($product->is_active && ! $active) {
            $result['deactivated']++;
        } elseif (! $product->is_active && $active) {
            $result['reactivated']++;
        }

        $product->is_active = $active;

        if ($product->isDirty(['name', 'unit', 'category_id', 'is_active'])) {
            $result['changed']++;

            if (count($result['changes']) < 20) {
                $result['changes'][] = $product->getOriginal('name').' → '.collect($product->getDirty())->except('tally_guid')->map(fn ($v, $k) => "$k=$v")->implode(', ');
            }
        }
    }

    /** Name as compared: upper case, single spaces, no trailing "(12345)". */
    private function key(string $name): string
    {
        $name = preg_replace('/\s*\((?:(?:IMP|LOC)-)?\d+\)\s*$/i', '', $name);

        return mb_strtoupper(trim((string) preg_replace('/\s+/', ' ', (string) $name)));
    }
}
