<?php

use App\Modules\TallySync\Services\TallyStockItemNames;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The earlier names of stock items renamed in Tally, as vouchers go on
 * naming them by the old one. A name changed before this is known only where
 * a stock count holds it with its product, so those are taken from there.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tally_stock_item_names', function (Blueprint $table): void {
            $table->id();
            $table->string('company_name');
            $table->string('name');
            $table->string('guid');

            $table->unique(['company_name', 'name']);
        });

        $counted = DB::table('stock_count_entries')
            ->join('stock_counts', 'stock_counts.id', '=', 'stock_count_entries.stock_count_id')
            ->join('products', 'products.id', '=', 'stock_count_entries.product_id')
            ->whereNotNull('products.tally_guid')
            ->whereNotExists(fn ($query) => $query->from('tally_masters')
                ->whereColumn('tally_masters.company_name', 'stock_counts.company_name')
                ->where('tally_masters.entity', 'stock_item')
                ->whereColumn('tally_masters.name', 'stock_count_entries.stock_item'))
            ->distinct()
            ->get(['stock_counts.company_name', 'stock_count_entries.stock_item', 'products.tally_guid']);

        foreach ($counted as $row) {
            DB::table('tally_stock_item_names')->insertOrIgnore([
                'company_name' => $row->company_name, 'name' => $row->stock_item, 'guid' => $row->tally_guid,
            ]);
        }

        $names = app(TallyStockItemNames::class);

        foreach ($counted->pluck('company_name')->unique() as $company) {
            $names->move($company, $names->current($company));
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('tally_stock_item_names');
    }
};
