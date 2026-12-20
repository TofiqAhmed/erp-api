<?php

namespace App\Modules\TallySync\Console\Commands;

use App\Modules\TallySync\Models\TallyMaster;
use App\Modules\TallySync\Models\TallySyncState;
use App\Modules\TallySync\Services\TallyProductSyncService;
use Illuminate\Console\Command;

class SyncTallyProducts extends Command
{
    protected $signature = 'tally-sync:sync-products
        {--company= : The Tally company (default: the one that reported last)}
        {--commit : Write the changes. Without this flag the command only reports what it would do.}';

    protected $description = 'Match Tally stock items to ERP products by name and bring their unit, category, name and active flag in line.';

    public function handle(TallyProductSyncService $products): int
    {
        $company = $this->option('company') ?: TallySyncState::query()->orderByDesc('last_synced_at')->value('company_name')
            ?? TallyMaster::query()->value('company_name');

        if (! $company) {
            $this->error('No Tally company has reported yet.');

            return self::FAILURE;
        }

        $commit = (bool) $this->option('commit');
        $result = $products->sync($company, $commit);

        $this->table(['Metric', 'Count'], [
            ['Tally stock items matched to a product', $result['matched']],
            ['  linked for the first time', $result['linked']],
            ['  products that change', $result['changed']],
            ['  made inactive (gone from Tally)', $result['deactivated']],
            ['  made active again', $result['reactivated']],
            ['Several products share the name (skipped)', count($result['ambiguous'])],
            ['No product with this name (not created)', count($result['unmatched'])],
        ]);

        foreach ($result['changes'] as $line) {
            $this->line("  $line");
        }

        if ($result['unmatched'] !== []) {
            $this->warn('Not in the ERP (first 10): '.implode(' | ', array_slice($result['unmatched'], 0, 10)));
        }

        $commit ? $this->info('Written.') : $this->warn('Dry run only. Re-run with --commit to write these changes.');

        return self::SUCCESS;
    }
}
