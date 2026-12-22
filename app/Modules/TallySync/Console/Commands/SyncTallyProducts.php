<?php

namespace App\Modules\TallySync\Console\Commands;

use App\Modules\TallySync\Models\TallyMaster;
use App\Modules\TallySync\Models\TallySyncState;
use App\Modules\TallySync\Services\TallyCatalogSyncService;
use Illuminate\Console\Command;

/**
 * Incoming masters keep the catalogue in step on their own; this rebuilds it
 * from every master already received, for example after the tables were
 * emptied.
 */
class SyncTallyProducts extends Command
{
    protected $signature = 'tally-sync:sync-products
        {--company= : The Tally company (default: the one that reported last)}
        {--commit : Write the changes. Without this flag the command only reports what it would do.}';

    protected $description = 'Build ERP units, categories and products from the Tally units, stock groups and stock items received so far.';

    public function handle(TallyCatalogSyncService $catalog): int
    {
        $company = $this->option('company') ?: TallySyncState::query()->orderByDesc('last_synced_at')->value('company_name')
            ?? TallyMaster::query()->value('company_name');

        if (! $company) {
            $this->error('No Tally company has reported yet.');

            return self::FAILURE;
        }

        $commit = (bool) $this->option('commit');
        $result = $catalog->sync($company, $commit);

        $this->table(['Metric', 'Count'], [
            ['Units created', $result['units']['created']],
            ['Units changed', $result['units']['updated']],
            ['Unit codes another unit already holds (left as they are)', count($result['units']['code_conflicts'])],
            ['Categories created', $result['categories']['created']],
            ['Categories changed', $result['categories']['updated']],
            ['Products created', $result['products']['created']],
            ['Products changed', $result['products']['updated']],
            ['  made inactive (gone from Tally)', $result['products']['deactivated']],
            ['  made active again', $result['products']['reactivated']],
            ['Part numbers another product already holds (left empty)', count($result['products']['part_no_conflicts'])],
        ]);

        foreach ($result['changes'] as $line) {
            $this->line("  $line");
        }

        if ($result['units']['code_conflicts'] !== []) {
            $this->warn('Unit code taken: '.implode(' | ', $result['units']['code_conflicts']));
        }

        if ($result['products']['part_no_conflicts'] !== []) {
            $this->warn('Part number taken: '.implode(' | ', array_slice($result['products']['part_no_conflicts'], 0, 10)));
        }

        $commit ? $this->info('Written.') : $this->warn('Dry run only. Re-run with --commit to write these changes.');

        return self::SUCCESS;
    }
}
