<?php

namespace App\Modules\Migration\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

#[Signature('app:clear-catalog-data
    {--commit : Actually delete the rows. Without this flag the command only reports what it would remove.}
    {--force : Skip the typed confirmation, for scripts.}')]
#[Description('Empty inventory and sales so they can be loaded afresh (products are kept), after saving every removed row to a backup file.')]
class ClearCatalogData extends Command
{
    /**
     * Tables emptied, children before parents. Products are never touched.
     *
     * @var list<string>
     */
    public const TABLES = [
        'stock_ledger_entries',
        'stock_batches',
        'stock_receipts',
        'stock_summary_imports',
        'sales',
        'sale_imports',
    ];

    public const CONFIRMATION = 'CLEAR';

    public function handle(): int
    {
        $counts = collect(self::TABLES)->mapWithKeys(fn (string $table) => [$table => DB::table($table)->count()]);

        $this->table(['Table', 'Rows'], $counts->map(fn (int $rows, string $table) => [$table, $rows])->values()->all());

        if (! $this->option('commit')) {
            $this->warn('Dry run only — re-run with --commit to delete these rows.');

            return self::SUCCESS;
        }

        if (! $this->option('force') && $this->ask('This deletes the rows above from '.DB::connection()->getDatabaseName().'. Type '.self::CONFIRMATION.' to continue') !== self::CONFIRMATION) {
            $this->warn('Cancelled, nothing was deleted.');

            return self::FAILURE;
        }

        $backup = $this->backUp();
        $this->info("Backup written to {$backup}");

        DB::transaction(function (): void {
            foreach (self::TABLES as $table) {
                DB::table($table)->delete();
            }
        });

        activity()->withProperties(['cleared' => $counts->all(), 'backup' => basename($backup)])->log('cleared inventory and sales');

        $this->info('Inventory and sales have been cleared. Products were kept.');

        return self::SUCCESS;
    }

    /**
     * One JSON object per line, per table, so the rows can be reloaded by hand.
     */
    private function backUp(): string
    {
        $directory = storage_path('app/backups');
        File::ensureDirectoryExists($directory);
        $path = $directory.'/clear-catalog-'.now()->format('Ymd-His').'.jsonl';
        $handle = fopen($path, 'w');

        foreach (self::TABLES as $table) {
            foreach (DB::table($table)->cursor() as $row) {
                fwrite($handle, json_encode(['table' => $table, 'row' => $row], JSON_UNESCAPED_UNICODE)."\n");
            }
        }

        fclose($handle);

        return $path;
    }
}
