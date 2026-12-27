<?php

namespace App\Modules\TallySync\Console\Commands;

use App\Modules\TallySync\Models\TallyLedgerPosting;
use App\Modules\TallySync\Models\TallyMaster;
use App\Modules\TallySync\Services\TallyLedgerNames;
use Illuminate\Console\Command;

class NoteTallyLedgerRenamed extends Command
{
    protected $signature = 'tally-sync:ledger-renamed
        {old : The name the vouchers still have}
        {new : The name the ledger has in Tally now}';

    protected $description = 'Give the vouchers of a ledger renamed in Tally before the ERP kept earlier names to its present name.';

    public function handle(TallyLedgerNames $names): int
    {
        [$old, $new] = [trim($this->argument('old')), trim($this->argument('new'))];
        $ledgers = TallyMaster::query()->where('entity', 'ledger')->where('name', $new)->get();

        if ($ledgers->count() !== 1) {
            $this->error($ledgers->isEmpty() ? "No ledger is named \"$new\"." : "More than one ledger is named \"$new\".");

            return self::FAILURE;
        }

        $ledger = $ledgers->sole();

        if (TallyMaster::query()->where('company_name', $ledger->company_name)->where('entity', 'ledger')->where('name', $old)->exists()) {
            $this->error("\"$old\" is a ledger of its own in Tally.");

            return self::FAILURE;
        }

        $postings = TallyLedgerPosting::query()->where('company_name', $ledger->company_name)->where('ledger_name', $old)->count();

        if ($postings === 0) {
            $this->error("No voucher names \"$old\".");

            return self::FAILURE;
        }

        $names->remember($ledger, $old);
        $this->info("$postings postings moved to \"{$ledger->name}\".");

        return self::SUCCESS;
    }
}
