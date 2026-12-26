<?php

namespace App\Modules\TallySync\Services;

use App\Modules\TallySync\Models\TallyMaster;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Follows a stock item through a change of name in Tally.
 *
 * Vouchers name their items, and Tally does not send a voucher again when an
 * item on it is renamed. So an item's earlier names are kept, and everything
 * written under one is moved to the name it has now.
 */
class TallyStockItemNames
{
    private const TABLE = 'tally_stock_item_names';

    /**
     * Takes note of the items about to be written under another name.
     *
     * @param  list<array<string, mixed>>  $rows  Stock item masters, with guid and name
     * @return array<string, string> the new name by the old one
     */
    public function renamed(string $companyName, array $rows): array
    {
        $held = TallyMaster::query()->whereIn('guid', array_column($rows, 'guid'))->pluck('name', 'guid');
        $renamed = [];

        foreach ($rows as $row) {
            $old = $held[$row['guid']] ?? null;

            if ($old !== null && $old !== $row['name']) {
                $renamed[$old] = $row['name'];
                DB::table(self::TABLE)->upsert(
                    [['company_name' => $companyName, 'name' => $old, 'guid' => $row['guid']]],
                    ['company_name', 'name'],
                    ['guid'],
                );
            }
        }

        return $renamed;
    }

    /**
     * Moves stock lines and stock counts from the old names to the new ones.
     *
     * @param  array<string, string>  $renamed
     */
    public function move(string $companyName, array $renamed): void
    {
        // Where an item takes a name another one gives up, all step aside
        // first, so that the two are never under one name.
        if (array_intersect($renamed, array_keys($renamed)) !== []) {
            $aside = [];

            foreach (array_keys($renamed) as $old) {
                $aside[$old] = 'renaming-'.Str::uuid();
                $this->moveOne($companyName, (string) $old, $aside[$old]);
            }

            $renamed = array_combine($aside, $renamed);
        }

        foreach ($renamed as $old => $new) {
            $this->moveOne($companyName, (string) $old, $new);
        }
    }

    private function moveOne(string $companyName, string $old, string $new): void
    {
        DB::table('tally_stock_lines')->where('company_name', $companyName)->where('stock_item', $old)->update(['stock_item' => $new]);

        $counts = DB::table('stock_counts')->where('company_name', $companyName)->pluck('id');
        DB::table('stock_count_entries')->whereIn('stock_count_id', $counts)->where('stock_item', $old)->update(['stock_item' => $new]);

        // A count holds an item once: where it has the new name already, the
        // row under the old one stays as it is.
        $rows = DB::table('stock_count_items')->whereIn('stock_count_id', $counts)->where('stock_item', $old)->pluck('id', 'stock_count_id');
        $taken = DB::table('stock_count_items')
            ->whereIn('stock_count_id', $rows->keys())
            ->whereNotIn('id', $rows->values())
            ->where('stock_item', $new)
            ->pluck('stock_count_id');
        DB::table('stock_count_items')->whereIn('id', $rows->except($taken->all())->values())->update(['stock_item' => $new]);
    }

    /**
     * The present name of every item by each earlier name, leaving out a name
     * another item has now.
     *
     * @return array<string, string>
     */
    public function current(string $companyName): array
    {
        $old = DB::table(self::TABLE)->where('company_name', $companyName)->pluck('guid', 'name');

        if ($old->isEmpty()) {
            return [];
        }

        $items = fn () => TallyMaster::query()->where('company_name', $companyName)->where('entity', 'stock_item');
        $names = $items()->whereIn('guid', $old->values())->pluck('name', 'guid');
        $taken = $items()->whereIn('name', $old->keys())->pluck('name')->flip();

        return $old
            ->reject(fn (string $guid, string $name): bool => $taken->has($name) || ! $names->has($guid))
            ->map(fn (string $guid): string => $names[$guid])
            ->all();
    }
}
