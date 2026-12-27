<?php

namespace App\Modules\TallySync\Services;

use Illuminate\Support\Facades\DB;

/**
 * Stock items renamed in Tally: their stock lines and stock counts follow.
 */
class TallyStockItemNames extends TallyMasterNames
{
    protected const ENTITY = 'stock_item';

    protected const TABLE = 'tally_stock_item_names';

    protected function moveOne(string $companyName, string $old, string $new): void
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
}
