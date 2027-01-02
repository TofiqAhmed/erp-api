<?php

namespace App\Modules\Sales\Console\Commands;

use App\Models\User;
use App\Modules\Sales\Models\SalesArea;
use App\Modules\Sales\Models\SalesAreaAssignment;
use App\Modules\Sales\Models\SalesAreaCustomer;
use App\Modules\Sales\Services\SalesAreaBook;
use App\Modules\TallySync\Models\TallyMaster;
use App\Modules\TallySync\Services\TallyCompanyContext;
use App\Modules\TallySync\Services\TallyCustomerGroups;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * Divides each salesman's customers in Tally between the locations that are
 * the salesman's: first by the place in the customer's name, then the rest so
 * that the locations come out as even as they can. Customers in a location
 * already stay there, so it can be run again for new ones.
 */
class DivideSalesCustomers extends Command
{
    protected $signature = 'sales:divide-customers
        {--dry-run : Only tell what would be written}
        {--list : Name the customers whose names tell no location of their salesman}
        {--by= : Email of the user who places them; the first Super Admin otherwise}';

    protected $description = "Divide each salesman's customers between the salesman's locations";

    /** How each location of the sheet is spelled in the names of customers. */
    private const SPELLINGS = [
        'MAKKAH' => 'makk?ah?|ka+k+[iy]+a|kikia|sh[ou]+[qk]i+y?a|مكة',
        'ZAHIDI' => 'zah?i?di',
        'JARWAL' => 'jarwal',
        'MALKAN' => 'malkan',
        'JAMOOM' => 'jamo+u?m',
        'BAHRAH' => 'bahrah?\b',
        'BIN LADEN CAMP' => 'bin lad[ei]n',
        'GULAIL' => 'gh?ulail',
        'SANAYA 1' => 'sanaya',
        'HI NAZLAH' => 'nazlah?',
        'AL-FAYHA' => 'fa[yi]ha',
        'HERAJ' => 'h[ae]ra+j',
        'KHUMRAH' => 'khumra',
        'QARINIYA' => 'qar[iy]?n[iy]+[ay]|qaryni|gr?[ea]r?[ea]?ni?ya',
        'SANABEL' => 'sanab[ei]l',
        'ULAYA' => 'u[a]?laya',
        'QUZAIN' => 'q[uw]+[ai]?z[ai]+n|kuzain',
        'K-10 to K-20' => 'k(?:ilo)? ?(?:1\d|20)\b',
        'MAHAMEET' => 'mah[ae]?me+[dt]',
        'HI JAVED / AlFIA' => 'jav[ei]d|alfia',
        'HARAZAT ~ MAHAMEET' => 'haraza',
        'AZIZIA (Niaz & Shabeeb customers)' => 'azizi',
        'CUSTOMERS OF AZIZIA' => 'azizi|عزيزية',
        'REHAB' => 'r[ei]hab',
        'HI SAFA' => 'safa\b',
        'HI MARWAH' => 'marwah?\b',
        'HALAGAH (OUTER)' => 'hala[gq]a',
        'HALAGAH' => 'hala[gq]a|hala\b|حلقة',
        'FAISALIYA' => 'faisali',
        'MADAIN FAHAD' => 'mada?in fahad',
        'WADI MAREEKH' => 'wadi m[au]r',
        'SULEMAN CAMP' => 'sul[ae]i?man camp',
        'WAZEERIA' => 'waze+ri',
        'AMEER FOAZ' => 'foaz|fawaz',
        'RAWABI' => 'rawabi',
        'QUWAIZAH' => 'quwaiz|khuaiz',
        'SULEMANIA' => 'sul[ae]i?mani',
        'HI NAKHEEL' => 'nakhe+l',
        'BA MAKKAH' => 'bab? makkah',
        'SHARAFIYA' => 'sharafi',
        'KHALID WALEED' => 'khalid (?:bin )?wal',
        'SH TOUBA' => '(?:shara)?th?ou?ba',
        'BANI MALIK' => 'bani malik',
        'AN NASEEM' => 'nase+m',
        'BALAD' => 'balad\b',
        'BAGHDADIYA' => 'bagh?dadi',
        'HINDAWIYA' => 'hind?awi',
        'RUWAIS' => 'ruwai[sz]',
        'AL HAMRA' => 'hamra\b',
        'MAKRONA' => 'makron',
        'MISHRIFAH' => 'mishrif',
        'BAWADI' => 'bawadi',
        'SH MUBAHIS' => 'mubahis',
        'SH 25' => '(?:sh|street|shara) ?25',
        'SH BALDIA' => 'baldi',
        'RABWAH' => 'rabwa',
        'AS SALAMAH' => 'salamah?\b',
        'FAZ DORE' => 'faz ?do',
        'HI NUZAH & SAFA' => 'nuzh?[ia]|safa\b',
        'HAMDANIA' => 'hamdh?ani',
        'SH HIRA' => 'hira\b',
        'SH QURAISH' => 'qur[ae]i?sh',
        'AL ZAHRAH' => 'zahra',
        'AL MOHAMMADIYAH' => 'mohamm?adi',
        'AL MARJAN' => 'marjan',
        'AL BASATEEN' => 'basat',
        'ABHUR JANOUBIA' => 'abh?u?r\b',
        'JURRANA' => 'jur+an',
        'SAIL KABEER' => 'sail kab',
        'HAWAIYA' => 'hawa?iy',
        'TAIF' => 'taif',
        'AL HADA' => 'hada\b',
        'SHARAYA' => 'sharaya',
        'MADINA' => 'madinah?\b|المدينة',
        'BADAR' => 'badar\b',
        'YANBU' => 'yanbu',
    ];

    /** Names of shops too, or places with others within them: only when the name tells no other. */
    private const LAST = ['MAKKAH', 'MADINA', 'KHUMRAH', 'HI MARWAH', 'REHAB', 'BAWADI'];

    public function handle(TallyCompanyContext $context, TallyCustomerGroups $groups, SalesAreaBook $book): int
    {
        $company = $context->tallyCompany();
        $by = $this->option('by') !== null
            ? User::query()->where('email', $this->option('by'))->first()
            : User::query()->whereHas('roles', fn ($role) => $role->where('name', 'Super Admin'))->orderBy('id')->first();
        if ($company === null || $by === null) {
            $this->error($company === null ? 'Tally has not sent any data yet.' : 'Nothing was done. There is no such user.');

            return self::FAILURE;
        }

        $today = today()->toDateString();
        $own = SalesAreaAssignment::query()->regular()->where('cancelled', false)
            ->where('from_date', '<=', $today)
            ->where(fn ($until) => $until->whereNull('to_date')->orWhere('to_date', '>=', $today))
            ->pluck('salesman', 'sales_area_id');
        /** @var Collection<string, Collection<int, SalesArea>> $areas */
        $areas = SalesArea::query()->ofCompany($company)->whereKey($own->keys())->orderBy('id')->get()
            ->groupBy(fn (SalesArea $area): string => $own[$area->id]);
        if ($areas->isEmpty()) {
            $this->error('Nothing was done. No location has a salesman: run sales:assign-salesmen first.');

            return self::FAILURE;
        }

        $groups->load($company);
        $placed = SalesAreaCustomer::query()->current()->pluck('sales_area_id', 'tally_guid');
        $customers = TallyMaster::query()
            ->where('company_name', $company)->where('entity', 'ledger')->where('deleted_in_tally', false)
            ->orderBy('name')
            ->pluck('name', 'guid')
            ->filter(fn (string $name): bool => $groups->isCustomer($name))
            ->groupBy(fn (string $name): string => $groups->holderOf($name), preserveKeys: true);

        $rows = [];
        $unnamed = [];
        $moves = [];
        foreach ($areas->sortKeys() as $salesman => $his) {
            $all = $customers->get($salesman, collect());
            $counts = $his->mapWithKeys(fn (SalesArea $area): array => [$area->id => $placed->filter(fn (int $id): bool => $id === $area->id)->count()])->all();
            $named = array_fill_keys($his->modelKeys(), 0);
            $rest = [];

            foreach ($all->diffKeys($placed) as $guid => $name) {
                $area = $this->areaNamedIn($name, $his);
                if ($area === null) {
                    $rest[$guid] = $name;

                    continue;
                }
                $moves[$area->id][] = (string) $guid;
                $named[$area->id]++;
                $counts[$area->id]++;
            }

            $even = array_fill_keys($his->modelKeys(), 0);
            foreach ($rest as $guid => $name) {
                // The one with the fewest, in the order of the sheet.
                $id = array_search(min($counts), $counts, true);
                $moves[$id][] = (string) $guid;
                $even[$id]++;
                $counts[$id]++;
                $unnamed[] = [$salesman, $name, $his->firstWhere('id', $id)->name];
            }

            foreach ($his as $area) {
                $rows[] = [$salesman, $area->name, $named[$area->id], $even[$area->id], $counts[$area->id]];
            }
        }

        if (! $this->option('dry-run')) {
            $byId = $areas->flatten()->keyBy('id');
            SalesArea::query()->getConnection()->transaction(function () use ($moves, $byId, $book, $by): void {
                foreach ($moves as $id => $guids) {
                    $book->place($guids, $byId[$id], $by);
                }
            });
        }

        $this->table(['Salesman', 'Location', 'By name', 'Divided evenly', 'Customers now'], $rows);
        if ($this->option('list')) {
            $this->table(['Salesman', 'Customer', 'Put in'], $unnamed);
        }
        $total = array_sum(array_map(count(...), $moves));
        $this->info("$total customers ".($this->option('dry-run') ? 'would be put' : 'put').' in locations: '.($total - count($unnamed)).' by the place in their name, '.count($unnamed).' divided evenly.');
        $without = $customers->diffKeys($areas)->map->count();
        $this->line($without->sum().' customers are of nobody with a location: '.$without->map(fn (int $count, string $holder): string => "$holder $count")->implode(', ').'.');
        if ($this->option('dry-run')) {
            $this->comment('A dry run: nothing was changed.');
        }

        return self::SUCCESS;
    }

    /**
     * The location a customer's name tells: the last one in it, as in "Fahad
     * Store Nuzha Bawadi, Gulail".
     *
     * @param  Collection<int, SalesArea>  $areas
     */
    private function areaNamedIn(string $customer, Collection $areas): ?SalesArea
    {
        $name = trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($customer)));
        $found = null;
        $best = [-1, -1];

        foreach ($areas as $area) {
            $spelling = self::SPELLINGS[$area->name] ?? preg_quote(mb_strtolower($area->name), '/');
            if (! preg_match_all("/\b(?:$spelling)/u", $name, $matches, PREG_OFFSET_CAPTURE)) {
                continue;
            }
            $rank = [in_array($area->name, self::LAST, true) ? 0 : 1, end($matches[0])[1]];
            if ($rank > $best) {
                $best = $rank;
                $found = $area;
            }
        }

        return $found;
    }
}
