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
 * already in a zone stay where they are, so it can be run again. Zones made
 * before they followed the sheet are first put right.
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

        $this->followSheet($company);

        $zones = SalesZone::query()->where('company_name', $company)->pluck('id', 'name');
        $missing = collect(LoadSalesZones::SHEET)->keys()->diff($zones->keys());
        if ($missing->isNotEmpty()) {
            $this->error('Nothing was assigned. There is no zone named '.$missing->implode(', ').'.');

            return self::FAILURE;
        }

        $placed = 0;
        $left = [];
        DB::transaction(function () use ($company, $zones, &$placed, &$left): void {
            $areas = SalesArea::query()->ofCompany($company)->orderBy('id')->lockForUpdate()->get();

            foreach (LoadSalesZones::SHEET as $zoneName => $names) {
                $zone = $zones[$zoneName];
                foreach ($names as $name) {
                    $same = $areas->filter(fn (SalesArea $area): bool => mb_strtolower($area->name) === mb_strtolower($name));
                    if ($same->contains('sales_zone_id', $zone)) {
                        continue;
                    }

                    $area = $same->firstWhere('sales_zone_id', null);
                    if ($area === null) {
                        $left[] = "$name ($zoneName)";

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

    /**
     * The sheet's "Zone 1 & 2" was Zone 2 at first, and the locations of its
     * "Zone 3 & 9" were divided between those two, which gave them a second
     * salesman. The spare Zone 18 becomes that zone.
     */
    private function followSheet(string $company): void
    {
        DB::transaction(function () use ($company): void {
            $zones = SalesZone::query()->where('company_name', $company)->lockForUpdate()->get()->keyBy('name');

            if (! $zones->has('Zone 1 & 2') && $zones->has('Zone 2')) {
                $zones['Zone 2']->update(['name' => 'Zone 1 & 2']);
            }

            $old = [['Zone 3', 'GULAIL (Niaz)', 'GULAIL'], ['Zone 3', 'MADAIN FAHAD', 'MADAIN FAHAD'], ['Zone 9', 'WADI MAREEKH (Niaz)', 'WADI MAREEKH'], ['Zone 9', 'SULEMAN CAMP', 'SULEMAN CAMP']];
            if ($zones->has('Zone 3 & 9') || ! $zones->has('Zone 3') || ! $zones->has('Zone 9')) {
                return;
            }

            $spare = $zones->get('Zone 18');
            if ($spare === null || $spare->areas()->exists()) {
                $spare = new SalesZone(['company_name' => $company]);
            }
            $spare->fill(['name' => 'Zone 3 & 9'])->save();

            foreach ($old as [$zone, $name, $inSheet]) {
                // Or taken out of it by hand since.
                SalesArea::query()->ofCompany($company)->where('name', $name)
                    ->where(fn ($in) => $in->where('sales_zone_id', $zones[$zone]->id)->orWhereNull('sales_zone_id'))
                    ->update(['sales_zone_id' => $spare->id, 'name' => $inSheet]);
            }
        });
    }
}
