<?php

namespace App\Modules\TallySync\Services;

use App\Modules\Procurement\Models\Product;
use App\Modules\Procurement\Models\ProductCategory;
use App\Modules\Procurement\Models\UnitOfMeasure;
use App\Modules\TallySync\Models\TallyMaster;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Builds the ERP catalogue from Tally: units from Tally units, categories from
 * stock groups and products from stock items. Tally is the only source, so
 * whatever it says about a name, part number, unit, group or whether the item
 * still exists is written over the ERP copy. Fields Tally has no notion of
 * (description, weight, shelf life) are never touched.
 *
 * A master is matched by its GUID once linked. Otherwise a unit is matched by
 * code, a category by name and a product by part number (Tally's mailing
 * name), among the rows not linked yet or linked to a GUID Tally no longer
 * has, so rows the ERP already had are linked rather than doubled, also when
 * Tally hands out new GUIDs. Nothing is deleted: a stock item removed from
 * Tally makes its product inactive.
 *
 * Without $commit the work is done inside a transaction that is rolled back,
 * so a dry run reports exactly what a real run would write.
 */
class TallyCatalogSyncService
{
    /**
     * Category for an item whose Tally group the ERP does not know.
     */
    public const UNCATEGORISED = 'Uncategorised';

    private const NOT_APPLICABLE = 'NOT APPLICABLE';

    private const MAX_CHANGES_LISTED = 20;

    /** The fallback category of the current run, once it exists. */
    private ?int $uncategorisedId = null;

    /**
     * @param  list<string>|null  $itemGuids  Only these stock items (null = all). Units and categories are always synced in full.
     * @return array{units: array{created: int, updated: int, code_conflicts: list<string>}, categories: array{created: int, updated: int}, products: array{created: int, updated: int, deactivated: int, reactivated: int, part_no_conflicts: list<string>}, changes: list<string>}
     */
    public function sync(string $companyName, bool $commit, ?array $itemGuids = null): array
    {
        $result = [
            'units' => ['created' => 0, 'updated' => 0, 'code_conflicts' => []],
            'categories' => ['created' => 0, 'updated' => 0],
            'products' => ['created' => 0, 'updated' => 0, 'deactivated' => 0, 'reactivated' => 0, 'part_no_conflicts' => []],
            'changes' => [],
        ];

        $this->uncategorisedId = null;
        DB::beginTransaction();

        try {
            $unitIds = $this->syncUnits($companyName, $result);
            $categoryIds = $this->syncCategories($companyName, $result);
            $this->syncProducts($companyName, $itemGuids, $unitIds, $categoryIds, $result);
        } catch (Throwable $exception) {
            DB::rollBack();

            throw $exception;
        }

        $commit ? DB::commit() : DB::rollBack();

        return $result;
    }

    /**
     * Simple units first, so a compound unit ("Ctn of 48 Pcs") can point at
     * the unit it counts in: 1 Ctn of 48 Pcs = 48 Pcs.
     *
     * @param  array<string, mixed>  $result
     * @return array<string, int> unit id by upper-cased Tally name
     */
    private function syncUnits(string $companyName, array &$result): array
    {
        $masters = $this->masters($companyName, 'unit')
            ->sortBy(fn (TallyMaster $master): int => $this->isCompoundUnit($master) ? 1 : 0);

        $units = UnitOfMeasure::query()->get();
        [$byGuid, $relinkable] = $this->splitByLink($units, $masters);
        $relinkableByCode = $relinkable->keyBy(fn (UnitOfMeasure $unit): string => $this->key($unit->code));
        $codeOwners = $units->mapWithKeys(fn (UnitOfMeasure $unit): array => [$this->key($unit->code) => $unit->id])->all();
        $ids = [];

        foreach ($masters as $master) {
            $unit = $byGuid->get($master->guid) ?? $relinkableByCode->pull($this->key($master->name));

            if ($unit === null && $master->deleted_in_tally) {
                continue;
            }

            $unit ??= new UnitOfMeasure;
            $code = $this->clean($master->name);
            $codeOwner = $codeOwners[$this->key($code)] ?? null;

            // The code is unique: a unit that would take one another unit
            // still holds is reported and left as it is, not allowed to stop the run.
            if ($codeOwner !== null && $codeOwner !== $unit->id) {
                $result['units']['code_conflicts'][] = $code;

                if ($unit->exists) {
                    $ids[$this->key($master->name)] = $unit->id;
                }

                continue;
            }

            $payload = $master->payload ?? [];
            $baseId = $this->isCompoundUnit($master) ? ($ids[$this->key((string) ($payload['additionalunits'] ?? ''))] ?? null) : null;
            $previousCode = $unit->exists ? $this->key($unit->code) : null;

            $unit->fill([
                'tally_guid' => $master->guid,
                'code' => $code,
                'name' => $this->clean((string) ($payload['originalname'] ?? '')) ?: $this->clean($master->name),
                'base_unit_id' => $baseId,
                'conversion_factor' => $baseId !== null ? max((float) ($payload['conversion'] ?? 1), 0) : 1,
            ]);

            $this->save($unit, $result['units'], 'unit');
            $ids[$this->key($master->name)] = $unit->id;

            if ($previousCode !== null) {
                unset($codeOwners[$previousCode]);
            }

            $codeOwners[$this->key($code)] = $unit->id;
        }

        return $ids;
    }

    /**
     * Parents before children, following Tally's group tree. A group whose
     * parent is missing (or a loop) becomes a main category.
     *
     * @param  array<string, mixed>  $result
     * @return array<string, int> category id by upper-cased Tally group name
     */
    private function syncCategories(string $companyName, array &$result): array
    {
        $pending = $this->masters($companyName, 'stock_group')->reject(fn (TallyMaster $master): bool => $master->deleted_in_tally)->values();
        $groupNames = $pending->mapWithKeys(fn (TallyMaster $master): array => [$this->key($master->name) => true]);

        [$byGuid, $relinkable] = $this->splitByLink(ProductCategory::query()->get(), $this->masters($companyName, 'stock_group'));
        $unlinkedByName = $relinkable->keyBy(fn (ProductCategory $category): string => $this->key($category->name));
        $nextSortOrder = (int) ProductCategory::query()->max('sort_order') + 1;
        $ids = [];

        while ($pending->isNotEmpty()) {
            $placed = false;

            foreach ($pending as $index => $master) {
                $parentKey = $this->key((string) $master->parent);
                $isTopLevel = $parentKey === '' || $parentKey === 'PRIMARY' || ! $groupNames->has($parentKey);

                if (! $isTopLevel && ! isset($ids[$parentKey])) {
                    continue;
                }

                $this->placeCategory($master, $isTopLevel ? null : $ids[$parentKey], $byGuid, $unlinkedByName, $nextSortOrder, $ids, $result);
                $pending->forget($index);
                $placed = true;
            }

            if (! $placed) {
                foreach ($pending as $master) {
                    $this->placeCategory($master, null, $byGuid, $unlinkedByName, $nextSortOrder, $ids, $result);
                }

                break;
            }
        }

        return $ids;
    }

    /**
     * @param  Collection<string, ProductCategory>  $byGuid
     * @param  Collection<string, ProductCategory>  $unlinkedByName
     * @param  array<string, int>  $ids
     * @param  array<string, mixed>  $result
     */
    private function placeCategory(TallyMaster $master, ?int $parentId, Collection $byGuid, Collection $unlinkedByName, int &$nextSortOrder, array &$ids, array &$result): void
    {
        $category = $byGuid->get($master->guid) ?? $unlinkedByName->pull($this->key($master->name)) ?? new ProductCategory;
        $name = $this->clean($master->name);

        if (! $category->exists) {
            $category->code = $this->categoryCode($name);
            $category->sort_order = $nextSortOrder++;
        }

        $category->fill(['tally_guid' => $master->guid, 'name' => $name, 'parent_id' => $parentId]);

        $this->save($category, $result['categories'], 'category');
        $ids[$this->key($master->name)] = $category->id;
    }

    /**
     * @param  list<string>|null  $itemGuids
     * @param  array<string, int>  $unitIds
     * @param  array<string, int>  $categoryIds
     * @param  array<string, mixed>  $result
     */
    private function syncProducts(string $companyName, ?array $itemGuids, array $unitIds, array $categoryIds, array &$result): void
    {
        $allItems = $this->masters($companyName, 'stock_item');
        $items = $itemGuids === null ? $allItems : $allItems->whereIn('guid', $itemGuids);

        $products = Product::query()->get();
        [$byGuid, $relinkable] = $this->splitByLink($products, $allItems);
        $unlinkedByPartNo = $relinkable->whereNotNull('part_no')->keyBy(fn (Product $product): string => $this->key($product->part_no));
        $partNoOwners = $products->whereNotNull('part_no')->mapWithKeys(fn (Product $product): array => [$this->key($product->part_no) => $product->id])->all();
        $skuOwners = $products->mapWithKeys(fn (Product $product): array => [$this->key($product->sku) => $product->id])->all();

        foreach ($items as $item) {
            $partNo = $this->partNumber($item);
            $product = $byGuid->get($item->guid) ?? ($partNo !== null ? $unlinkedByPartNo->pull($this->key($partNo)) : null);

            if ($product === null && $item->deleted_in_tally) {
                continue;
            }

            $product ??= new Product;
            $wasActive = $product->exists ? $product->is_active : null;

            if ($partNo !== null && isset($partNoOwners[$this->key($partNo)]) && $partNoOwners[$this->key($partNo)] !== $product->id) {
                $result['products']['part_no_conflicts'][] = $this->clean($item->name).' ('.$partNo.')';
                $partNo = null;
            }

            if (! $product->exists) {
                $product->sku = $this->sku($partNo, $item->guid, $skuOwners);
            }

            $unit = $this->unitName($item);

            $product->fill([
                'tally_guid' => $item->guid,
                'name' => $this->clean($item->name),
                'part_no' => $partNo,
                'unit' => $unit,
                'per_unit' => $unit,
                'default_uom_id' => $unit !== null ? ($unitIds[$this->key($unit)] ?? null) : null,
                'category_id' => $categoryIds[$this->key((string) $item->parent)] ?? $this->uncategorisedId(),
                'is_active' => ! $item->deleted_in_tally,
            ]);

            if ($wasActive === true && ! $product->is_active) {
                $result['products']['deactivated']++;
            } elseif ($wasActive === false && $product->is_active) {
                $result['products']['reactivated']++;
            }

            $this->save($product, $result['products'], 'product', $result['changes']);

            if ($partNo !== null) {
                $partNoOwners[$this->key($partNo)] = $product->id;
            }

            $skuOwners[$this->key($product->sku)] = $product->id;
        }
    }

    /**
     * @param  array<string, mixed>  $counts
     * @param  list<string>|null  $changes
     */
    private function save(UnitOfMeasure|ProductCategory|Product $model, array &$counts, string $kind, ?array &$changes = null): void
    {
        if (! $model->exists) {
            $model->save();
            $counts['created']++;

            return;
        }

        if (! $model->isDirty()) {
            return;
        }

        if ($changes !== null && count($changes) < self::MAX_CHANGES_LISTED) {
            $changes[] = $model->getOriginal('name').' → '.collect($model->getDirty())->map(fn (mixed $value, string $field): string => "$field=$value")->implode(', ');
        }

        $model->save();
        $counts['updated']++;
    }

    private function uncategorisedId(): int
    {
        return $this->uncategorisedId ??= ProductCategory::query()->firstOrCreate(
            ['name' => self::UNCATEGORISED, 'parent_id' => null, 'tally_guid' => null],
            ['code' => $this->categoryCode(self::UNCATEGORISED), 'sort_order' => (int) ProductCategory::query()->max('sort_order') + 1],
        )->id;
    }

    /**
     * Tally keeps the ERP part number ("IMP-901481", "101003") in the stock
     * item's mailing name.
     */
    private function partNumber(TallyMaster $item): ?string
    {
        $mailingName = ($item->payload ?? [])['mailingname'] ?? null;
        $partNo = mb_strtoupper($this->clean((string) (is_array($mailingName) ? ($mailingName[0] ?? '') : $mailingName)));

        return $partNo === '' || $partNo === mb_strtoupper($this->clean($item->name)) || mb_strlen($partNo) > 60 ? null : $partNo;
    }

    private function unitName(TallyMaster $item): ?string
    {
        $unit = $this->clean((string) (($item->payload ?? [])['baseunits'] ?? ''));

        return $unit === '' || $this->key($unit) === self::NOT_APPLICABLE ? null : $unit;
    }

    /**
     * The part number when no other product holds it, otherwise a code made
     * from the Tally GUID.
     *
     * @param  array<string, int>  $skuOwners
     */
    private function sku(?string $partNo, string $guid, array $skuOwners): string
    {
        if ($partNo !== null && mb_strlen($partNo) <= 50 && ! isset($skuOwners[$this->key($partNo)])) {
            return $partNo;
        }

        return 'TALLY-'.strtoupper(substr(md5($guid), 0, 12));
    }

    private function categoryCode(string $name): string
    {
        $base = Str::limit(Str::upper(Str::slug($name, '_')) ?: 'CATEGORY', 24, '');
        $code = $base;

        for ($suffix = 2; ProductCategory::query()->where('code', $code)->exists(); $suffix++) {
            $code = "{$base}_{$suffix}";
        }

        return $code;
    }

    /**
     * Splits ERP rows into those linked to one of these Tally masters, keyed
     * by GUID, and those that may be linked anew: never linked, or linked to
     * a GUID Tally no longer has, as when the company is split or rebuilt
     * and its masters come back under new GUIDs. Relinking such a row keeps
     * everything the ERP added to it (weight, shelf life, the records that
     * point at it) instead of leaving it behind next to a new copy.
     *
     * @template TModel of UnitOfMeasure|ProductCategory|Product
     *
     * @param  Collection<int, TModel>  $rows
     * @param  Collection<int, TallyMaster>  $masters
     * @return array{0: Collection<string, TModel>, 1: Collection<int, TModel>}
     */
    private function splitByLink(Collection $rows, Collection $masters): array
    {
        $knownGuids = $masters->pluck('guid')->flip();
        [$linked, $relinkable] = $rows->partition(fn (Model $row): bool => $row->tally_guid !== null && $knownGuids->has($row->tally_guid));

        return [$linked->keyBy('tally_guid'), $relinkable->values()];
    }

    private function isCompoundUnit(TallyMaster $master): bool
    {
        return strcasecmp((string) (($master->payload ?? [])['issimpleunit'] ?? 'Yes'), 'No') === 0;
    }

    /**
     * @return Collection<int, TallyMaster>
     */
    private function masters(string $companyName, string $entity): Collection
    {
        return TallyMaster::query()->where('company_name', $companyName)->where('entity', $entity)->orderBy('id')->get();
    }

    /** Tally pads names with runs of spaces; the ERP keeps single ones. */
    private function clean(string $value): string
    {
        return trim((string) preg_replace('/\s+/', ' ', html_entity_decode($value, ENT_QUOTES | ENT_HTML5)));
    }

    private function key(?string $value): string
    {
        return mb_strtoupper($this->clean((string) $value));
    }
}
