<?php

namespace App\Modules\Sales\Console\Commands;

use App\Modules\Sales\Models\SalesArea;
use App\Modules\Sales\Models\SalesZone;
use App\Modules\TallySync\Services\TallyCompanyContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Starts the zones off: the zones, empty, and the locations of the sheet
 * "Zonal division of market for sales, December 2026", in no zone and with no
 * salesman or customers. sales:assign-zones puts them in the sheet's zones; the
 * rest is chosen on the Sales zones page.
 */
class LoadSalesZones extends Command
{
    protected $signature = 'sales:load-zones';

    protected $description = 'Create the zones and locations of the December 2026 sheet, not yet in a zone';

    /**
     * The locations of each zone as the sheet has them, every zone with one
     * salesman. MAKKAH, GULAIL, WADI MAREEKH, HI SAFA and HAMDANIA are in two.
     */
    public const SHEET = [
        'Zone 1' => ['MAKKAH', 'ZAHIDI', 'JARWAL'],
        'Zone 1 & 2' => ['MAKKAH', 'MALKAN', 'JAMOOM', 'BAHRAH', 'BIN LADEN CAMP'],
        'Zone 3' => ['GULAIL', 'SANAYA 1', 'HI NAZLAH', 'AL-FAYHA'],
        'Zone 4' => ['HERAJ', 'KHUMRAH', 'QARINIYA', 'SANABEL'],
        'Zone 5' => ['ULAYA', 'QUZAIN'],
        'Zone 6' => ['K-10 to K-20', 'MAHAMEET', 'HI JAVED / AlFIA', 'HARAZAT ~ MAHAMEET'],
        'Zone 7' => ['AZIZIA (Niaz & Shabeeb customers)', 'REHAB', 'HI SAFA', 'HI MARWAH', 'HALAGAH (OUTER)'],
        'Zone 8' => ['HALAGAH', 'CUSTOMERS OF AZIZIA', 'FAISALIYA', 'HI SAFA'],
        'Zone 3 & 9' => ['GULAIL', 'MADAIN FAHAD', 'WADI MAREEKH', 'SULEMAN CAMP'],
        'Zone 9' => ['WAZEERIA', 'AMEER FOAZ', 'RAWABI', 'QUWAIZAH', 'SULEMANIA', 'HI NAKHEEL', 'WADI MAREEKH'],
        'Zone 10' => ['BA MAKKAH', 'SHARAFIYA', 'KHALID WALEED', 'SH TOUBA', 'BANI MALIK', 'AN NASEEM', 'BALAD', 'BAGHDADIYA', 'HINDAWIYA', 'RUWAIS', 'AL HAMRA'],
        'Zone 11' => ['MAKRONA', 'MISHRIFAH', 'BAWADI', 'SH MUBAHIS', 'SH 25', 'SH BALDIA', 'RABWAH', 'AS SALAMAH', 'FAZ DORE', 'HI NUZAH & SAFA', 'HAMDANIA'],
        'Zone 12' => ['SH HIRA', 'SH QURAISH', 'AL ZAHRAH', 'AL MOHAMMADIYAH', 'AL MARJAN', 'AL BASATEEN', 'ABHUR JANOUBIA'],
        'Zone 13' => ['JURRANA', 'SAIL KABEER', 'HAWAIYA', 'TAIF', 'AL HADA', 'SHARAYA'],
        'Zone 14' => ['MADINA', 'BADAR', 'YANBU'],
        'Zone 15' => ['HAMDANIA', 'RAHMANIA', 'BRYMAN', 'HI SAMEER', 'HI AJWAD'],
        'Zone 16' => ['FROSYAH', 'AL RYADH', 'ASFAN'],
        'Zone 17' => ['DAHABAN', 'THUWAL', 'RABIGH'],
    ];

    public function handle(TallyCompanyContext $context): int
    {
        $company = $context->tallyCompany();
        if ($company === null) {
            $this->error('Tally has not sent any data yet.');

            return self::FAILURE;
        }
        if (SalesZone::query()->where('company_name', $company)->exists() || SalesArea::query()->ofCompany($company)->exists()) {
            $this->error('There are zones or locations already. Change them on the Sales zones page.');

            return self::FAILURE;
        }

        DB::transaction(function () use ($company): void {
            foreach (array_keys(self::SHEET) as $name) {
                SalesZone::query()->create(['company_name' => $company, 'name' => $name]);
            }
            foreach (array_merge(...array_values(self::SHEET)) as $name) {
                SalesArea::query()->create(['company_name' => $company, 'name' => $name]);
            }
        });
        $this->info(count(self::SHEET).' zones and '.count(array_merge(...array_values(self::SHEET))).' locations created.');

        return self::SUCCESS;
    }
}
