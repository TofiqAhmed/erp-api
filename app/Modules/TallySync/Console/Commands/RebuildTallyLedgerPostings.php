<?php

namespace App\Modules\TallySync\Console\Commands;

use App\Modules\TallySync\Models\TallyVoucher;
use App\Modules\TallySync\Services\TallyLedgerPostingWriter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RebuildTallyLedgerPostings extends Command
{
    protected $signature = 'tally-sync:rebuild-postings
        {--company= : Only this Tally company (default: all)}';

    protected $description = 'Rebuild the per-ledger postings from the vouchers already held. Run once after upgrading; new vouchers keep them up to date.';

    public function handle(TallyLedgerPostingWriter $postings): int
    {
        $vouchers = TallyVoucher::query()
            ->when($this->option('company'), fn ($query, string $company) => $query->where('company_name', $company));

        $bar = $this->output->createProgressBar((clone $vouchers)->count());

        $vouchers->select(['id', 'company_name', 'payload'])->chunkById(200, function ($chunk) use ($postings, $bar): void {
            DB::transaction(fn () => $postings->rewrite($chunk));
            $bar->advance($chunk->count());
        });

        $bar->finish();
        $this->newLine();
        $this->info('Postings rebuilt.');

        return self::SUCCESS;
    }
}
