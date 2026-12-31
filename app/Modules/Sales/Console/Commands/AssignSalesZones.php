<?php

namespace App\Modules\Sales\Console\Commands;

use App\Modules\Sales\Models\SalesArea;
use App\Modules\Sales\Models\SalesZone;
use App\Modules\TallySync\Services\TallyCompanyContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Puts the locations that have no zone in theirs, as in the December 2026
 * sheet, making the zones and locations first when there are none. Locations
 * already in a zone stay where they are, so it can be run again.
 */
class AssignSalesZones extends Command
{
    protected $signature = 'sales:assign-zones';

    protected $description = 'Put the sales locations without a zone in the zones of the December 2026 sheet';

    public function handle(TallyCompanyContext $context): int
    {
        $company = $context->tallyCompany();
        if ($company === null) {
            $this->error('Tally has not sent any data yet.');

            return self::FAILURE;
        }
        if (! SalesZone::query()->where('company_name', $company)->exists() && ! SalesArea::query()->ofCompany($company)->exists()) {
            $this->call('sales:load-zones');
        }

        $zones = SalesZone::query()->where('company_name', $company)->pluck('id', 'name');
        $missing = collect(LoadSalesZones::SHEET)->keys()->map(fn (int $number): string => "Zone $number")->diff($zones->keys());
        if ($missing->isNotEmpty()) {
            $this->error('Nothing was assigned. There is no zone named '.$missing->implode(', ').'.');

            return self::FAILURE;
        }

        $placed = 0;
        $left = [];
        DB::transaction(function () use ($company, $zones, &$placed, &$left): void {
            $areas = SalesArea::query()->ofCompany($company)->orderBy('id')->lockForUpdate()->get();

            foreach (LoadSalesZones::SHEET as $number => $names) {
                $zone = $zones["Zone $number"];
                foreach ($names as $name) {
                    $same = $areas->filter(fn (SalesArea $area): bool => mb_strtolower($area->name) === mb_strtolower($name));
                    if ($same->contains('sales_zone_id', $zone)) {
                        continue;
                    }

                    $area = $same->firstWhere('sales_zone_id', null);
                    if ($area === null) {
                        $left[] = "$name (Zone $number)";

                        continue;
                    }
                    $area->update(['sales_zone_id' => $zone]);
                    $placed++;
                }
            }
        });

        $this->info("$placed locations put in their zones.");
        if ($left !== []) {
            $this->warn('Left as they are, being in another zone, renamed or removed: '.implode(', ', $left));
        }

        return self::SUCCESS;
    }
}
