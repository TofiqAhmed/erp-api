<?php

namespace App\Modules\Access\Console\Commands;

use App\Modules\Access\Services\TransactionalDataResetter;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Support\Facades\Log;

/**
 * Only from the server's command line: a web address that deletes data can be
 * opened by anyone who finds its key in a log or a browser history.
 */
class ResetTransactionalData extends Command
{
    use ConfirmableTrait;

    protected $signature = 'data:reset-transactions
        {--force : Run without asking, also in production}';

    protected $description = 'Delete every order, shipment, quote, stock entry and product for good. Users and set-up data stay.';

    public function handle(TransactionalDataResetter $resetter): int
    {
        $this->line('Tables to empty: '.implode(', ', TransactionalDataResetter::TABLES));

        // Always asks (in every environment) unless --force.
        if (! $this->confirmToProceed('This deletes every row of these tables for good. Take a backup first.', fn (): bool => true)) {
            $this->line('Nothing was changed.');

            return self::FAILURE;
        }

        Log::warning('Transactional data reset');
        $resetter->reset();
        $this->info('All transactional data has been deleted.');

        return self::SUCCESS;
    }
}
