<?php

namespace App\Modules\Sales\Console\Commands;

use App\Modules\Sales\Models\SalesArea;
use App\Modules\Sales\Models\SalesZone;
use App\Modules\TallySync\Services\TallyCompanyContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Starts the zones off: zones 1 to 18, empty, and the locations of the sheet
 * "Zonal division of market for sales, December 2026", in no zone and with no
 * salesman or customers. sales:assign-zones puts them in the sheet's zones; the
 * rest is chosen on the Sales zones page.
 */
class LoadSalesZones extends Command
{
    protected $signature = 'sales:load-zones';

    protected $description = 'Create zones 1 to 18 and the locations of the December 2026 sheet, not yet in a zone';

    private const ZONES = 18;

    /**
     * The locations of each zone in the sheet, which has MAKKAH, HI SAFA and
     * HAMDANIA in two zones each. Its "Zone 1 & 2" is zone 2 here, and the
     * locations of its "Zone 3 & 9" are divided between those two.
     */
    public const SHEET = [
        1 => ['MAKKAH', 'ZAHIDI', 'JARWAL'],
        2 => ['MAKKAH', 'MALKAN', 'JAMOOM', 'BAHRAH', 'BIN LADEN CAMP'],
        3 => ['GULAIL', 'SANAYA 1', 'HI NAZLAH', 'AL-FAYHA', 'GULAIL (Niaz)', 'MADAIN FAHAD'],
        4 => ['HERAJ', 'KHUMRAH', 'QARINIYA', 'SANABEL'],
        5 => ['ULAYA', 'QUZAIN'],
        6 => ['K-10 to K-20', 'MAHAMEET', 'HI JAVED / AlFIA', 'HARAZAT ~ MAHAMEET'],
        7 => ['AZIZIA (Niaz & Shabeeb customers)', 'REHAB', 'HI SAFA', 'HI MARWAH', 'HALAGAH (OUTER)'],
        8 => ['HALAGAH', 'CUSTOMERS OF AZIZIA', 'FAISALIYA', 'HI SAFA'],
        9 => ['WAZEERIA', 'AMEER FOAZ', 'RAWABI', 'QUWAIZAH', 'SULEMANIA', 'HI NAKHEEL', 'WADI MAREEKH', 'WADI MAREEKH (Niaz)', 'SULEMAN CAMP'],
        10 => ['BA MAKKAH', 'SHARAFIYA', 'KHALID WALEED', 'SH TOUBA', 'BANI MALIK', 'AN NASEEM', 'BALAD', 'BAGHDADIYA', 'HINDAWIYA', 'RUWAIS', 'AL HAMRA'],
        11 => ['MAKRONA', 'MISHRIFAH', 'BAWADI', 'SH MUBAHIS', 'SH 25', 'SH BALDIA', 'RABWAH', 'AS SALAMAH', 'FAZ DORE', 'HI NUZAH & SAFA', 'HAMDANIA'],
        12 => ['SH HIRA', 'SH QURAISH', 'AL ZAHRAH', 'AL MOHAMMADIYAH', 'AL MARJAN', 'AL BASATEEN', 'ABHUR JANOUBIA'],
        13 => ['JURRANA', 'SAIL KABEER', 'HAWAIYA', 'TAIF', 'AL HADA', 'SHARAYA'],
        14 => ['MADINA', 'BADAR', 'YANBU'],
        15 => ['HAMDANIA', 'RAHMANIA', 'BRYMAN', 'HI SAMEER', 'HI AJWAD'],
        16 => ['FROSYAH', 'AL RYADH', 'ASFAN'],
        17 => ['DAHABAN', 'THUWAL', 'RABIGH'],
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
            foreach (range(1, self::ZONES) as $number) {
                SalesZone::query()->create(['company_name' => $company, 'name' => "Zone $number"]);
            }
            foreach (array_merge(...self::SHEET) as $name) {
                SalesArea::query()->create(['company_name' => $company, 'name' => $name]);
            }
        });
        $this->info(self::ZONES.' zones and '.count(array_merge(...self::SHEET)).' locations created.');

        return self::SUCCESS;
    }
}
