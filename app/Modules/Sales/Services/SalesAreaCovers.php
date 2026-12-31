<?php

namespace App\Modules\Sales\Services;

use App\Modules\Sales\Models\SalesAreaAssignment;
use App\Modules\Sales\Models\SalesAreaCustomer;
use App\Modules\TallySync\Models\TallyMaster;
use App\Modules\TallySync\Services\TallySalesmanMonths;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * What covering a location moves from the salesman who was away to the one who
 * covered: the money of its customers received in the away one's name on the
 * covered days, and those days' sales to them. Money anyone else collected
 * stays with whoever collected it.
 */
class SalesAreaCovers
{
    /** @var array<string, Collection<int, array<string, mixed>>> Customers' figures by days */
    private array $figures = [];

    public function __construct(private readonly TallySalesmanMonths $months) {}

    /**
     * The covers with a day in the period.
     *
     * @return Collection<int, SalesAreaAssignment>
     */
    public function during(string $company, CarbonInterface $from, CarbonInterface $to): Collection
    {
        return SalesAreaAssignment::query()
            ->covers()
            ->during($from, $to)
            ->whereHas('area', fn ($area) => $area->ofCompany($company))
            ->with('area.zone')
            ->orderBy('from_date')
            ->orderBy('id')
            ->get();
    }

    /**
     * The receipts as they count for the commission. A voucher with customers
     * of several locations is divided, each part with its share of the discount.
     *
     * @param  Collection<int, array<string, mixed>>  $receipts  Of TallyRecoveryReader
     * @return Collection<int, array<string, mixed>>
     */
    public function receipts(string $company, Collection $receipts): Collection
    {
        if ($receipts->isEmpty()) {
            return $receipts;
        }

        $covers = $this->during($company, Carbon::parse($receipts->min('date')), Carbon::parse($receipts->max('date')))->groupBy('sales_area_id');
        if ($covers->isEmpty()) {
            return $receipts;
        }

        $places = $this->places($company, $covers->keys()->all());

        return $receipts->flatMap(function (array $receipt) use ($covers, $places): array {
            $parts = collect($receipt['lines'])->groupBy(function (array $line) use ($receipt, $covers, $places): string {
                return $this->coverOf($line, $receipt, $covers, $places)->salesman ?? $receipt['salesman'];
            });

            if ($parts->count() === 1) {
                return [[...$receipt, 'salesman' => (string) $parts->keys()->first()]];
            }

            return $parts->map(function (Collection $lines, string $salesman) use ($receipt): array {
                $credited = $lines->sum('amount');
                $share = $receipt['credited'] != 0 ? $credited / $receipt['credited'] : 0;

                return [
                    ...$receipt, 'salesman' => $salesman, 'lines' => $lines->values()->all(), 'credited' => $credited,
                    'discount' => $receipt['discount'] * $share, 'rounded_off' => $receipt['rounded_off'] * $share,
                ];
            })->values()->all();
        })->values();
    }

    /**
     * Each payment of the covered locations' customers on the covered days, with
     * its location and its share of the voucher's discount: what came in the
     * away salesman's name, which the cover moves, and what the one who covered
     * collected in their own, which was theirs already.
     *
     * @param  Collection<int, SalesAreaAssignment>  $covers  With their areas
     * @param  Collection<int, array<string, mixed>>  $receipts  Of TallyRecoveryReader
     * @return Collection<int, array<string, mixed>>
     */
    public function collected(string $company, Collection $covers, Collection $receipts): Collection
    {
        $covers = $covers->groupBy('sales_area_id');
        $places = $this->places($company, $covers->keys()->all());

        return $receipts->flatMap(fn (array $receipt): array => collect($receipt['lines'])
            ->map(function (array $line) use ($receipt, $covers, $places): ?array {
                $cover = $this->coverOf($line, $receipt, $covers, $places)
                    ?? $this->coverOf($line, $receipt, $covers, $places, 'salesman');
                $share = $receipt['credited'] != 0 ? $line['amount'] / $receipt['credited'] : 0;

                return $cover === null ? null : [
                    ...$receipt, ...$line, 'area' => $cover->area->name, 'zone' => $cover->area->zoneName(), 'credited' => $line['amount'],
                    'discount' => $receipt['discount'] * $share, 'rounded_off' => $receipt['rounded_off'] * $share,
                ];
            })
            ->filter()
            ->all())->values();
    }

    /**
     * The cover that a payment falls under: of the location the customer was
     * in on the day, for the salesman in whose name it came. With 'salesman'
     * for $whose, the cover that they were doing instead.
     *
     * @param  array<string, mixed>  $line
     * @param  array<string, mixed>  $receipt
     * @param  Collection<int, Collection<int, SalesAreaAssignment>>  $covers  By location
     * @param  Collection<string, Collection<int, SalesAreaCustomer>>  $places
     */
    private function coverOf(array $line, array $receipt, Collection $covers, Collection $places, string $whose = 'covers_for'): ?SalesAreaAssignment
    {
        foreach ($places[mb_strtoupper($line['customer'])] ?? [] as $place) {
            $cover = self::holds($place, $receipt['date']) ? $covers[$place->sales_area_id]->first(
                fn (SalesAreaAssignment $cover): bool => $cover->{$whose} === $receipt['salesman'] && self::holds($cover, $receipt['date'])
            ) : null;

            if ($cover !== null) {
                return $cover;
            }
        }

        return null;
    }

    /**
     * What the cover's customers bought and paid on its days in the period,
     * those of the salesman who was away only.
     *
     * @return Collection<int, array<string, mixed>> As of TallySalesmanMonths
     */
    public function customers(string $company, SalesAreaAssignment $cover, CarbonInterface $from, CarbonInterface $to): Collection
    {
        $first = max($from->toDateString(), $cover->from_date->toDateString());
        $last = min($to->toDateString(), $cover->to_date->toDateString());

        return $this->places($company, [$cover->sales_area_id])
            ->flatMap(fn (Collection $places, string $customer): array => $places->map(fn (SalesAreaCustomer $place): array => [
                'customer' => $customer,
                'from' => max($first, $place->from_date?->toDateString() ?? $first),
                'to' => min($last, $place->to_date?->toDateString() ?? $last),
            ])->all())
            ->filter(fn (array $days): bool => $days['from'] <= $days['to'])
            ->groupBy(fn (array $days): string => "{$days['from']} {$days['to']}")
            ->flatMap(function (Collection $days, string $key) use ($company, $cover): Collection {
                $covered = $days->pluck('customer')->flip();
                $this->figures["$company $key"] ??= $this->months->customersBetween($company, Carbon::parse($days[0]['from']), Carbon::parse($days[0]['to']));

                return $this->figures["$company $key"]
                    ->where('salesman', $cover->covers_for)
                    ->filter(fn (array $row): bool => $covered->has(mb_strtoupper($row['customer'])));
            })
            ->values();
    }

    /**
     * A salesman's customers in the period without what others covered.
     *
     * @param  Collection<int, array<string, mixed>>  $rows  Of TallySalesmanMonths
     * @return Collection<int, array<string, mixed>>
     */
    public function without(string $company, string $salesman, Collection $rows, CarbonInterface $from, CarbonInterface $to): Collection
    {
        $covered = $this->during($company, $from, $to)
            ->where('covers_for', $salesman)
            ->flatMap(fn (SalesAreaAssignment $cover): Collection => $this->customers($company, $cover, $from, $to))
            ->groupBy('customer');

        return $rows
            ->map(function (array $row) use ($covered): array {
                foreach (['sales', 'returns', 'net_sales', 'recovery'] as $figure) {
                    $row[$figure] = round($row[$figure] - ($covered->get($row['customer'])?->sum($figure) ?? 0), 2);
                }

                return $row;
            })
            ->filter(fn (array $row): bool => $row['sales'] != 0 || $row['returns'] != 0 || $row['recovery'] != 0)
            ->values();
    }

    /**
     * Where customers were and when, by the customer's upper-case name of now.
     *
     * @param  list<int>  $areas
     * @return Collection<string, Collection<int, SalesAreaCustomer>>
     */
    public function places(string $company, array $areas): Collection
    {
        $places = SalesAreaCustomer::query()->whereIn('sales_area_id', $areas)->get();
        $names = TallyMaster::query()
            ->where('company_name', $company)
            ->where('entity', 'ledger')
            ->whereIn('guid', $places->pluck('tally_guid')->unique())
            ->pluck('name', 'guid');

        return $places
            ->filter(fn (SalesAreaCustomer $place): bool => isset($names[$place->tally_guid]))
            ->groupBy(fn (SalesAreaCustomer $place): string => mb_strtoupper($names[$place->tally_guid]));
    }

    public static function holds(SalesAreaAssignment|SalesAreaCustomer $days, string $date): bool
    {
        return ($days->from_date === null || $days->from_date->toDateString() <= $date)
            && ($days->to_date === null || $days->to_date->toDateString() >= $date);
    }
}
