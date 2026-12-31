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
 * salesman or customers. All of that is chosen on the Sales zones page.
 */
class LoadSalesZones extends Command
{
    protected $signature = 'sales:load-zones';

    protected $description = 'Create zones 1 to 18 and the locations of the December 2026 sheet, not yet in a zone';

    private const ZONES = 18;

    /** In the order of the sheet, which has MAKKAH, HI SAFA and HAMDANIA in two zones each. */
    private const LOCATIONS = [
        'MAKKAH', 'ZAHIDI', 'JARWAL',
        'MAKKAH', 'MALKAN', 'JAMOOM', 'BAHRAH', 'BIN LADEN CAMP',
        'GULAIL', 'SANAYA 1', 'HI NAZLAH', 'AL-FAYHA', 'GULAIL (Niaz)', 'MADAIN FAHAD',
        'HERAJ', 'KHUMRAH', 'QARINIYA', 'SANABEL',
        'ULAYA', 'QUZAIN',
        'K-10 to K-20', 'MAHAMEET', 'HI JAVED / AlFIA', 'HARAZAT ~ MAHAMEET',
        'AZIZIA (Niaz & Shabeeb customers)', 'REHAB', 'HI SAFA', 'HI MARWAH', 'HALAGAH (OUTER)',
        'HALAGAH', 'CUSTOMERS OF AZIZIA', 'FAISALIYA', 'HI SAFA',
        'WAZEERIA', 'AMEER FOAZ', 'RAWABI', 'QUWAIZAH', 'SULEMANIA', 'HI NAKHEEL', 'WADI MAREEKH', 'WADI MAREEKH (Niaz)', 'SULEMAN CAMP',
        'BA MAKKAH', 'SHARAFIYA', 'KHALID WALEED', 'SH TOUBA', 'BANI MALIK', 'AN NASEEM', 'BALAD', 'BAGHDADIYA', 'HINDAWIYA', 'RUWAIS', 'AL HAMRA',
        'MAKRONA', 'MISHRIFAH', 'BAWADI', 'SH MUBAHIS', 'SH 25', 'SH BALDIA', 'RABWAH', 'AS SALAMAH', 'FAZ DORE', 'HI NUZAH & SAFA', 'HAMDANIA',
        'SH HIRA', 'SH QURAISH', 'AL ZAHRAH', 'AL MOHAMMADIYAH', 'AL MARJAN', 'AL BASATEEN', 'ABHUR JANOUBIA',
        'JURRANA', 'SAIL KABEER', 'HAWAIYA', 'TAIF', 'AL HADA', 'SHARAYA',
        'MADINA', 'BADAR', 'YANBU',
        'HAMDANIA', 'RAHMANIA', 'BRYMAN', 'HI SAMEER', 'HI AJWAD',
        'FROSYAH', 'AL RYADH', 'ASFAN',
        'DAHABAN', 'THUWAL', 'RABIGH',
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
            foreach (self::LOCATIONS as $name) {
                SalesArea::query()->create(['company_name' => $company, 'name' => $name]);
            }
        });
        $this->info(self::ZONES.' zones and '.count(self::LOCATIONS).' locations created.');

        return self::SUCCESS;
    }
}
