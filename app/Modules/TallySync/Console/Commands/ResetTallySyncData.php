<?php

namespace App\Modules\TallySync\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Empties every table the Tally sync fills, so the agent can send everything
 * again from scratch. Business tables are left alone: products keep their
 * tally_guid link, stock batches their Tally figures, purchase orders their
 * import numbers, and the agent keeps its token.
 */
class ResetTallySyncData extends Command
{
    use ConfirmableTrait;

    /**
     * Children before the tables they point to. A table not created yet (a
     * migration still to run) is skipped.
     *
     * @var list<string>
     */
    public const TABLES = [
        'tally_ledger_postings',
        'tally_employee_ledgers',
        'tally_sync_requests',
        'tally_vouchers',
        'tally_masters',
        'tally_sync_batches',
        'tally_sync_events',
        'tally_sync_states',
    ];

    protected $signature = 'tally-sync:reset
        {--force : Run without asking, also in production}';

    protected $description = 'Empty every Tally sync table (vouchers, masters, links, requests, agent state) so the agent sends everything again. Delete agent.db on the Tally PC too.';

    public function handle(): int
    {
        $tables = array_values(array_filter(self::TABLES, fn (string $table): bool => Schema::hasTable($table)));

        if ($tables === []) {
            $this->info('No Tally sync tables exist yet; nothing to empty.');

            return self::SUCCESS;
        }

        $this->table(['Table', 'Rows'], array_map(
            fn (string $table): array => [$table, number_format(DB::table($table)->count())],
            $tables,
        ));
        $skipped = array_diff(self::TABLES, $tables);
        if ($skipped !== []) {
            $this->line('Not created yet, skipped: '.implode(', ', $skipped));
        }

        // Always asks (in every environment) unless --force; take a backup first.
        if (! $this->confirmToProceed('This deletes every row above for good. Take a backup first.', fn (): bool => true)) {
            $this->line('Nothing was changed.');

            return self::FAILURE;
        }

        Schema::withoutForeignKeyConstraints(function () use ($tables): void {
            foreach ($tables as $table) {
                DB::table($table)->truncate();
                $this->line("Emptied {$table}");
            }
        });

        $this->newLine();
        $this->info('Tally sync data cleared.');
        $this->line('Next: run the migrations, then on the Tally PC stop the agent, delete agent.db (keep config.json) and start it again.');

        return self::SUCCESS;
    }
}
