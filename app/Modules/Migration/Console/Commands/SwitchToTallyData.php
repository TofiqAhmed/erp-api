<?php

namespace App\Modules\Migration\Console\Commands;

use App\Modules\TallySync\Models\TallyMaster;
use App\Modules\TallySync\Models\TallySyncState;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

/**
 * Moves a database over to Tally as the only source of business data: the
 * old hand-entered and Excel-imported rows (products, suppliers, stock,
 * sales, orders, shipments, quotes) are saved to a backup file and removed,
 * then the catalogue, suppliers, stock and sales are rebuilt from the Tally
 * data already received. No Tally sync table is emptied or changed, and the
 * command stops if their row counts move.
 */
#[Signature('app:switch-to-tally-data
    {--commit : Actually do it. Without this flag the command only reports what it would remove.}
    {--force : Skip the typed confirmation, for scripts.}')]
#[Description('Remove the old non-Tally business data (after a backup) and rebuild products, suppliers, stock and sales from the Tally data. Tally sync data is never touched.')]
class SwitchToTallyData extends Command
{
    /**
     * Emptied in this order, children before parents.
     *
     * @var list<string>
     */
    public const TABLES = [
        'approval_request_actions',
        'approval_requests',
        'stock_ledger_entries',
        'stock_batches',
        'stock_receipts',
        'stock_summary_imports',
        'sales',
        'sale_imports',
        'branch_closed_days',
        'container_items',
        'containers',
        'shipment_items',
        'shipments',
        'purchase_order_payments',
        'purchase_order_documents',
        'purchase_order_charge_revisions',
        'purchase_order_item_packings',
        'purchase_order_items',
        'purchase_orders',
        'supplier_quote_items',
        'supplier_quotes',
        'supplier_items',
        'staging_order_book_rows',
        'staging_unload_register_rows',
        'products',
        'product_categories',
        'units_of_measure',
        'suppliers',
    ];

    /**
     * The real data from Tally. Counted before and after; never written to
     * except tally_sales and tally_stock_lines, which are rebuilt from the
     * vouchers (and so are only checked to exist).
     *
     * @var list<string>
     */
    public const TALLY_TABLES = [
        'tally_masters',
        'tally_vouchers',
        'tally_sync_states',
        'tally_sync_batches',
        'tally_sync_events',
        'tally_sync_requests',
        'tally_employee_ledgers',
    ];

    public const CONFIRMATION = 'SWITCH TO TALLY';

    public function handle(): int
    {
        $missing = collect([...self::TABLES, ...self::TALLY_TABLES, 'tally_sales', 'tally_stock_lines', 'tally_ledger_postings', 'stock_counts'])
            ->reject(fn (string $table): bool => Schema::hasTable($table));

        if ($missing->isNotEmpty()) {
            $this->error('Run "php artisan migrate --force" first. Missing tables: '.$missing->implode(', '));

            return self::FAILURE;
        }

        $company = TallySyncState::query()->orderByDesc('last_synced_at')->value('company_name') ?? TallyMaster::query()->value('company_name');
        $stockItems = $company === null ? 0 : TallyMaster::query()->where('company_name', $company)->where('entity', 'stock_item')->where('deleted_in_tally', false)->count();

        if ($stockItems === 0) {
            $this->error('No Tally stock items have been received, so there would be nothing to rebuild the products from. Nothing was changed.');

            return self::FAILURE;
        }

        $tallyBefore = $this->counts(self::TALLY_TABLES);
        $toRemove = $this->counts(self::TABLES);

        $this->info('Database: '.DB::connection()->getDatabaseName()." · Tally company: {$company} ({$stockItems} stock items)");
        $this->line('Tally data, kept as it is:');
        $this->table(['Table', 'Rows'], $this->rows($tallyBefore));
        $this->line('Old data to remove (saved to a backup file first):');
        $this->table(['Table', 'Rows'], $this->rows($toRemove));

        if (! $this->option('commit')) {
            $this->warn('Dry run only, nothing was changed. Re-run with --commit to do it.');

            return self::SUCCESS;
        }

        if (! $this->option('force') && $this->ask('This removes the old rows above. Type '.self::CONFIRMATION.' to continue') !== self::CONFIRMATION) {
            $this->warn('Cancelled, nothing was changed.');

            return self::FAILURE;
        }

        $backup = $this->backUp();
        $kept = $this->erpOnlyFields();
        $this->info("1/6 Backup of the removed rows: {$backup}");

        // One transaction, so a failure part-way leaves every old row in place.
        DB::transaction(function (): void {
            Schema::withoutForeignKeyConstraints(function (): void {
                foreach (self::TABLES as $table) {
                    DB::table($table)->delete();
                }
            });
        });
        $this->info('2/6 Old data removed.');

        $this->info('3/6 Products, groups and units from Tally:');
        $this->call('tally-sync:sync-products', ['--company' => $company, '--commit' => true]);
        $this->info('4/6 Suppliers from Tally:');
        $this->call('tally-sync:sync-suppliers', ['--company' => $company, '--commit' => true]);
        $restored = $this->restore($kept);
        $this->info("   Weight and shelf life put back on {$restored['products']} products, currency and payment terms on {$restored['suppliers']} suppliers.");
        $this->info('5/6 Ledger postings, stock lines and sales from the Tally vouchers:');
        $this->call('tally-sync:rebuild-postings');
        $this->call('tally-sync:rebuild-stock-and-sales');
        $this->info('6/6 Tally employee ledgers to HR employees (sure matches only):');
        $this->call('tally-sync:link-employees', ['--company' => $company, '--commit' => true]);

        $tallyAfter = $this->counts(self::TALLY_TABLES);
        // Linking employees only adds links; everything else must be unchanged.
        $moved = collect($tallyBefore)->filter(fn (int $rows, string $table): bool => $table === 'tally_employee_ledgers'
            ? $tallyAfter[$table] < $rows
            : $tallyAfter[$table] !== $rows);

        activity()->withProperties(['removed' => $toRemove, 'backup' => basename($backup), 'tally_company' => $company])->log('switched to Tally data');

        if ($moved->isNotEmpty()) {
            $this->error('Tally table counts changed: '.$moved->keys()->implode(', ').'. If the agent was sending meanwhile this is expected; otherwise check them.');

            return self::FAILURE;
        }

        $this->info('Done. Tally data was not touched; products, suppliers, stock and sales now come from it.');

        return self::SUCCESS;
    }

    /**
     * What Tally does not hold and was typed into the ERP: a product's weight
     * and shelf life (by part number) and a supplier's currency and payment
     * terms (by name), to put back on the rebuilt rows.
     *
     * @return array{products: array<string, array{weight: mixed, weight_unit: ?string, shelf_life_days: mixed}>, suppliers: array<string, array{currency_id: mixed, payment_terms: mixed, payment_days: mixed}>}
     */
    private function erpOnlyFields(): array
    {
        $units = DB::table('units_of_measure')->pluck('code', 'id');

        $products = DB::table('products')->whereNotNull('part_no')
            ->where(fn ($query) => $query->whereNotNull('weight')->orWhereNotNull('shelf_life_days'))
            ->get(['part_no', 'weight', 'weight_uom_id', 'shelf_life_days'])
            ->mapWithKeys(fn ($row): array => [mb_strtolower(trim($row->part_no)) => [
                'weight' => $row->weight,
                'weight_unit' => $row->weight_uom_id === null ? null : ($units[$row->weight_uom_id] ?? null),
                'shelf_life_days' => $row->shelf_life_days,
            ]])->all();

        $suppliers = DB::table('suppliers')
            ->where(fn ($query) => $query->whereNotNull('currency_id')->orWhereNotNull('payment_terms')->orWhereNotNull('payment_days'))
            ->get(['name', 'currency_id', 'payment_terms', 'payment_days'])
            ->mapWithKeys(fn ($row): array => [mb_strtolower(trim($row->name)) => [
                'currency_id' => $row->currency_id,
                'payment_terms' => $row->payment_terms,
                'payment_days' => $row->payment_days,
            ]])->all();

        return ['products' => $products, 'suppliers' => $suppliers];
    }

    /**
     * Puts the ERP-only fields back where the rebuilt row has none of its own.
     *
     * @param  array{products: array<string, array<string, mixed>>, suppliers: array<string, array<string, mixed>>}  $kept
     * @return array{products: int, suppliers: int}
     */
    private function restore(array $kept): array
    {
        $units = DB::table('units_of_measure')->get(['id', 'code'])->mapWithKeys(fn ($unit): array => [mb_strtolower($unit->code) => $unit->id]);
        $done = ['products' => 0, 'suppliers' => 0];

        foreach (DB::table('products')->whereNotNull('part_no')->get(['id', 'part_no', 'weight', 'shelf_life_days']) as $product) {
            $old = $kept['products'][mb_strtolower(trim($product->part_no))] ?? null;

            if ($old === null) {
                continue;
            }

            $changes = array_filter([
                'weight' => $product->weight === null && $old['weight'] !== null ? $old['weight'] : null,
                'weight_uom_id' => $product->weight === null && $old['weight_unit'] !== null ? ($units[mb_strtolower($old['weight_unit'])] ?? null) : null,
                'shelf_life_days' => $product->shelf_life_days === null ? $old['shelf_life_days'] : null,
            ], fn ($value): bool => $value !== null);

            if ($changes !== []) {
                DB::table('products')->where('id', $product->id)->update($changes);
                $done['products']++;
            }
        }

        foreach (DB::table('suppliers')->get(['id', 'name', 'currency_id', 'payment_terms', 'payment_days']) as $supplier) {
            $old = $kept['suppliers'][mb_strtolower(trim($supplier->name))] ?? null;

            if ($old === null) {
                continue;
            }

            $changes = array_filter([
                'currency_id' => $supplier->currency_id === null ? $old['currency_id'] : null,
                'payment_terms' => $supplier->payment_terms === null ? $old['payment_terms'] : null,
                'payment_days' => $supplier->payment_days === null ? $old['payment_days'] : null,
            ], fn ($value): bool => $value !== null);

            if ($changes !== []) {
                DB::table('suppliers')->where('id', $supplier->id)->update($changes);
                $done['suppliers']++;
            }
        }

        return $done;
    }

    /**
     * @param  list<string>  $tables
     * @return array<string, int>
     */
    private function counts(array $tables): array
    {
        return collect($tables)->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->count()])->all();
    }

    /**
     * @param  array<string, int>  $counts
     * @return list<array{string, int}>
     */
    private function rows(array $counts): array
    {
        return collect($counts)->map(fn (int $rows, string $table): array => [$table, $rows])->values()->all();
    }

    /**
     * One JSON object per line, per table, so any row can be put back by hand.
     */
    private function backUp(): string
    {
        $directory = storage_path('app/backups');
        File::ensureDirectoryExists($directory);
        $path = $directory.'/switch-to-tally-'.now()->format('Ymd-His').'.jsonl';
        $handle = fopen($path, 'w');

        foreach (self::TABLES as $table) {
            foreach (DB::table($table)->orderBy('id')->lazyById(1000) as $row) {
                fwrite($handle, json_encode(['table' => $table, 'row' => $row], JSON_UNESCAPED_UNICODE)."\n");
            }
        }

        fclose($handle);

        return $path;
    }
}
