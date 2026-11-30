<?php

namespace App\Modules\Migration\Console\Commands;

use App\Modules\Procurement\Services\TallyProductImportService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('app:import-tally-products
    {--file= : Path to the Tally "List of Stock Categories" xlsx export}
    {--commit : Actually write the new products. Without this flag the command only reports what it would do.}')]
#[Description('Import product names from a Tally Prime "List of Stock Categories" export, skipping the bold Tally stock-category header rows and the trailing summary row.')]
class ImportTallyStockItems extends Command
{
    private const DEFAULT_FILE = 'Z:\TOUFEEQ\Master 21Nov260923.xlsx';

    public function handle(TallyProductImportService $importer): int
    {
        $path = $this->option('file') ?: self::DEFAULT_FILE;

        if (! is_file($path)) {
            $this->error("File not found: {$path}");

            return self::FAILURE;
        }

        $result = $importer->import($path, (bool) $this->option('commit'));

        $this->table(['Metric', 'Count'], [
            ['Tally group/category header rows skipped', $result['groups_skipped']],
            ['Blank rows skipped', $result['blank_skipped']],
            ['Already exist in products table (skipped)', $result['duplicates_existing']],
            ['Duplicate within the file itself (skipped)', $result['duplicates_in_file']],
            ['New products to import', $result['created']],
        ]);

        if (! $result['committed']) {
            $this->warn('Dry run only — re-run with --commit to write these '.$result['created'].' products.');
        } else {
            $this->info('Imported '.$result['created'].' products.');
        }

        return self::SUCCESS;
    }
}
