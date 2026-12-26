<?php

namespace App\Modules\TallySync\Console\Commands;

use App\Modules\TallySync\Models\TallyMaster;
use App\Modules\TallySync\Models\TallyVoucher;
use App\Modules\TallySync\Services\TallyStockAndSalesWriter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RebuildTallyStockAndSales extends Command
{
    protected $signature = 'tally-sync:rebuild-stock-and-sales
        {--company= : Only this Tally company (default: all)}
        {--base-type= : Only vouchers of this Tally base type, such as Purchase (default: all)}';

    protected $description = 'Rebuild the stock lines and sales rows from the vouchers already held. Run once after upgrading; new vouchers keep them up to date.';

    public function handle(TallyStockAndSalesWriter $writer): int
    {
        $vouchers = TallyVoucher::query()
            ->when($this->option('company'), fn ($query, string $company) => $query->where('company_name', $company))
            ->when($this->option('base-type'), fn ($query, string $baseType) => $query->whereIn(
                'voucher_type',
                TallyMaster::query()->where('entity', 'voucher_type')->where('parent', $baseType)->pluck('name')->push($baseType)->unique(),
            ));

        $bar = $this->output->createProgressBar((clone $vouchers)->count());

        $vouchers->select(TallyStockAndSalesWriter::COLUMNS)->chunkById(200, function ($chunk) use ($writer, $bar): void {
            DB::transaction(fn () => $writer->rewrite($chunk));
            $bar->advance($chunk->count());
        });

        $bar->finish();
        $this->newLine();
        $this->info('Stock lines and sales rebuilt.');

        return self::SUCCESS;
    }
}
