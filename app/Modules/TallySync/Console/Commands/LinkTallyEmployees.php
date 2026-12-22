<?php

namespace App\Modules\TallySync\Console\Commands;

use App\Modules\TallySync\Services\TallyEmployeeLedgerService;
use Illuminate\Console\Command;

class LinkTallyEmployees extends Command
{
    protected $signature = 'tally-sync:link-employees
        {--company= : The Tally company (default: the one that reported last)}
        {--commit : Write the links. Without this flag the command only reports what it would do.}';

    protected $description = 'Link Tally employee ledgers (loan, end of service, salary payable) to HR employees by name.';

    public function handle(TallyEmployeeLedgerService $ledgers): int
    {
        $company = $this->option('company') ?: $ledgers->company();

        if (! $company) {
            $this->error('No Tally company has reported yet.');

            return self::FAILURE;
        }

        $commit = (bool) $this->option('commit');
        $result = $ledgers->link($company, $commit);

        $this->table(['Metric', 'Count'], [
            ['Ledgers linked to an employee now', $result['linked']],
            ['Already linked, or unlinked by hand (left as they are)', $result['already']],
            ['Not sure who it is (settle on the Tally employees screen)', count($result['ambiguous'])],
            ['No employee with this name', count($result['unmatched'])],
        ]);

        if ($result['ambiguous'] !== []) {
            $this->warn('Not sure: '.implode(' | ', $result['ambiguous']));
        }

        if ($result['unmatched'] !== []) {
            $this->warn('No match (link these by hand on the employee page): '.implode(' | ', $result['unmatched']));
        }

        $commit ? $this->info('Written.') : $this->warn('Dry run only. Re-run with --commit to write these links.');

        return self::SUCCESS;
    }
}
