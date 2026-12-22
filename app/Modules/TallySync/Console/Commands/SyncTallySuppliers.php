<?php

namespace App\Modules\TallySync\Console\Commands;

use App\Modules\TallySync\Models\TallyMaster;
use App\Modules\TallySync\Models\TallySyncState;
use App\Modules\TallySync\Services\TallySupplierSyncService;
use Illuminate\Console\Command;

/**
 * Incoming ledgers keep the suppliers in step on their own; this rebuilds
 * them from every ledger already received, for example after the table was
 * emptied.
 */
class SyncTallySuppliers extends Command
{
    protected $signature = 'tally-sync:sync-suppliers
        {--company= : The Tally company (default: the one that reported last)}
        {--commit : Write the changes. Without this flag the command only reports what it would do.}';

    protected $description = 'Build ERP suppliers from the Tally ledgers under the supplier groups received so far.';

    public function handle(TallySupplierSyncService $suppliers): int
    {
        $company = $this->option('company') ?: TallySyncState::query()->orderByDesc('last_synced_at')->value('company_name')
            ?? TallyMaster::query()->value('company_name');

        if (! $company) {
            $this->error('No Tally company has reported yet.');

            return self::FAILURE;
        }

        $commit = (bool) $this->option('commit');
        $result = $suppliers->sync($company, $commit);

        $this->line('Supplier groups: '.implode(' | ', array_keys($suppliers->supplierGroups($company))));
        $this->table(['Metric', 'Count'], [
            ['Suppliers created', $result['created']],
            ['Suppliers changed', $result['updated']],
            ['  made inactive (deleted in Tally or moved out of the supplier groups)', $result['deactivated']],
            ['  made active again', $result['reactivated']],
        ]);

        foreach ($result['changes'] as $line) {
            $this->line("  $line");
        }

        $commit ? $this->info('Written.') : $this->warn('Dry run only. Re-run with --commit to write these changes.');

        return self::SUCCESS;
    }
}
