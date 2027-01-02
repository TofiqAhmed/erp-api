<?php

namespace App\Modules\Sales\Console\Commands;

use App\Models\User;
use App\Modules\Sales\Models\SalesArea;
use App\Modules\Sales\Models\SalesAreaAssignment;
use App\Modules\Sales\Models\SalesAreaCustomer;
use App\Modules\Sales\Models\SalesZone;
use App\Modules\TallySync\Services\TallyCompanyContext;
use App\Modules\TallySync\Services\TallyCustomerGroups;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Gives the locations of the December 2026 sheet to the salesmen it names,
 * putting them in their zones first. A location that has or had a salesman
 * already is left alone, so it can be run again. With --fresh, all zones,
 * locations, their history and their customers are deleted and made anew.
 */
class AssignSalesZoneSalesmen extends Command
{
    protected $signature = 'sales:assign-salesmen
        {--dry-run : Only tell what would be written}
        {--fresh : First delete every zone and location, with its salesmen, covers and customers}
        {--force : Delete without asking}
        {--by= : Email of the user the history names; the first Super Admin otherwise}';

    protected $description = 'Give the sales locations to the salesmen of the December 2026 sheet, from 1 January 2027';

    /** The first day, and the one the history says it was written on, as the company asked. */
    private const DAY = '2027-01-01';

    private const NOTES = 'From the December 2026 zone sheet';

    /** One for each zone; the sheet has nobody for zones 15 to 17. */
    private const SALESMEN = [
        'Zone 1' => 'Khadim', 'Zone 1 & 2' => 'Noman', 'Zone 3' => 'Shabeeb', 'Zone 4' => 'Nishaj', 'Zone 5' => 'Noman', 'Zone 6' => 'Qasim',
        'Zone 7' => 'Qasim', 'Zone 8' => 'Zakir', 'Zone 3 & 9' => 'Niaz', 'Zone 9' => 'Shabeeb', 'Zone 10' => 'Shabeeb', 'Zone 11' => 'Niaz',
        'Zone 12' => 'Shabeeb', 'Zone 13' => 'Nishaj', 'Zone 14' => 'Mazhar',
    ];

    public function handle(TallyCompanyContext $context, TallyCustomerGroups $groups): int
    {
        $company = $context->tallyCompany();
        if ($company === null) {
            $this->error('Tally has not sent any data yet.');

            return self::FAILURE;
        }

        $by = $this->option('by') !== null
            ? User::query()->where('email', $this->option('by'))->first()
            : User::query()->whereHas('roles', fn ($role) => $role->where('name', 'Super Admin'))->orderBy('id')->first();
        if ($by === null) {
            $this->error('Nothing was assigned. There is no such user to name in the history.');

            return self::FAILURE;
        }

        $groups->load($company);
        $unknown = array_diff(self::SALESMEN, $groups->salesmen());
        if ($unknown !== []) {
            $this->error('Nothing was assigned. Tally has no salesman named '.implode(', ', array_unique($unknown)).'.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $fresh = (bool) $this->option('fresh');
        if ($fresh && ! $this->agreed($company, $dryRun)) {
            return self::FAILURE;
        }

        $given = [];
        $missing = [];
        $kept = 0;
        $other = [];
        // All or nothing; a dry run does the same and takes it back.
        DB::beginTransaction();
        try {
            if ($fresh) {
                $this->clear($company);
            }
            if ($this->call('sales:assign-zones') !== self::SUCCESS) {
                DB::rollBack();

                return self::FAILURE;
            }

            $areas = SalesArea::query()->ofCompany($company)->with('zone')->orderBy('id')->lockForUpdate()->get();

            foreach (self::SALESMEN as $zone => $salesman) {
                foreach (LoadSalesZones::SHEET[$zone] as $name) {
                    $area = $areas->first(fn (SalesArea $area): bool => $area->zone?->name === $zone && mb_strtolower($area->name) === mb_strtolower($name));
                    if ($area === null) {
                        $missing[] = "$name ($zone)";

                        continue;
                    }

                    $own = $area->assignments()->regular()->where('cancelled', false)->orderByDesc('from_date')->first();
                    if ($own !== null) {
                        if ($own->salesman === $salesman) {
                            $kept++;
                        } else {
                            $other[] = "$name ($zone): {$own->salesman} from {$own->from_date->format('d/m/Y')}, the sheet has $salesman";
                        }

                        continue;
                    }

                    $given[$salesman] = ($given[$salesman] ?? 0) + 1;
                    $row = new SalesAreaAssignment(['sales_area_id' => $area->id, 'salesman' => $salesman, 'from_date' => self::DAY, 'notes' => self::NOTES, 'created_by' => $by->id]);
                    // 9 in the morning in Saudi Arabia.
                    $row->created_at = Carbon::parse(self::DAY.' 06:00', 'UTC');
                    $row->save();
                }
            }

            $dryRun ? DB::rollBack() : DB::commit();
        } catch (Throwable $error) {
            DB::rollBack();

            throw $error;
        }

        ksort($given);
        $this->table(['Salesman', 'Locations'], array_map(null, array_keys($given), array_values($given)));
        $this->info(array_sum($given).' locations '.($dryRun ? 'would be given' : 'given')." to their salesmen from 01/01/2027, written by {$by->name}.");
        if ($kept > 0) {
            $this->line("$kept were the sheet's salesman's already.");
        }
        if ($other !== []) {
            $this->warn('Left as they are, having another salesman:');
            foreach ($other as $line) {
                $this->line($line);
            }
        }
        if ($missing !== []) {
            $this->warn('Not found in the zone of the sheet: '.implode(', ', $missing));
        }

        if ($dryRun) {
            $this->comment('A dry run: nothing was changed.');
        }

        return self::SUCCESS;
    }

    private function agreed(string $company, bool $dryRun): bool
    {
        $areas = SalesArea::query()->ofCompany($company)->select('id');
        $this->warn(sprintf(
            '%d zones, %d locations, %d lines of history (%d of them covers) and %d customers placed in locations are deleted first.',
            SalesZone::query()->where('company_name', $company)->count(),
            SalesArea::query()->ofCompany($company)->count(),
            SalesAreaAssignment::query()->whereIn('sales_area_id', $areas)->count(),
            SalesAreaAssignment::query()->covers()->whereIn('sales_area_id', $areas)->count(),
            SalesAreaCustomer::query()->whereIn('sales_area_id', $areas)->count(),
        ));

        return $dryRun || $this->option('force') || $this->confirm('This cannot be undone. Delete them?');
    }

    private function clear(string $company): void
    {
        $areas = SalesArea::query()->ofCompany($company)->pluck('id');
        SalesAreaCustomer::query()->whereIn('sales_area_id', $areas)->delete();
        SalesAreaAssignment::query()->whereIn('sales_area_id', $areas)->delete();
        SalesArea::query()->whereKey($areas)->delete();
        SalesZone::query()->where('company_name', $company)->delete();
    }
}
