<?php

namespace App\Modules\Sales\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Sales\Models\SalesArea;
use App\Modules\Sales\Models\SalesAreaAssignment;
use App\Modules\Sales\Models\SalesAreaCustomer;
use App\Modules\Sales\Models\SalesZone;
use App\Modules\Sales\Services\SalesAreaCovers;
use App\Modules\Sales\Services\SalesZoneAccess;
use App\Modules\TallySync\Services\TallyCustomerGroups;
use App\Modules\TallySync\Services\TallyRecoveryReader;
use App\Modules\TallySync\Services\TallySalesmanMonths;
use Carbon\Carbon;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * The zones with their locations: customers, what they bought and paid in a
 * month, the salesman, and who covers today.
 */
class SalesZoneController extends Controller
{
    public function __construct(
        private readonly SalesZoneAccess $access,
        private readonly TallyCustomerGroups $groups,
        private readonly TallyRecoveryReader $reader,
        private readonly SalesAreaCovers $covers,
        private readonly TallySalesmanMonths $months,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $company = $this->access->company($request, 'sales-zones.view', 'sales-zones.manage', 'sales-zones.assign');
        $key = $request->validate(['month' => ['nullable', 'date_format:Y-m']])['month'] ?? today()->format('Y-m');
        $month = Carbon::createFromFormat('!Y-m', $key);
        $today = today();

        $this->groups->load($company);
        $zones = SalesZone::query()->where('company_name', $company)->get()->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values();
        $areas = SalesArea::query()
            ->ofCompany($company)
            ->withCount(['customers' => fn ($customers) => $customers->current()])
            ->with(['assignments' => fn ($assignments) => $assignments->during($today, $today)])
            ->orderBy('id')
            ->get();
        $places = $this->covers->places($company, $areas->pluck('id')->all());
        $sales = $this->sales($company, $month, $places);
        $recovery = $this->recovery($company, $month, $places);
        $row = fn (SalesArea $area): array => [
            'id' => $area->id,
            'name' => $area->name,
            'customers' => $area->customers_count,
            'sales' => round($sales[$area->id] ?? 0, 2),
            'recovery' => round($recovery[$area->id] ?? 0, 2),
            'salesman' => $area->assignments->firstWhere('covers_for', null)?->salesman,
            'cover' => $this->cover($area->assignments->firstWhere('covers_for', '!=', null)),
        ];

        return response()->json([
            'month' => $key,
            'zones' => $zones->map(fn (SalesZone $zone): array => [
                'id' => $zone->id,
                'name' => $zone->name,
                'areas' => $areas->where('sales_zone_id', $zone->id)->values()->map($row),
            ]),
            // Taken out of their zone, and not put in another one yet.
            'unassigned' => $areas->whereNull('sales_zone_id')->values()->map($row),
            'salesmen' => $this->groups->salesmen(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $company = $this->access->company($request, 'sales-zones.manage');
        $data = $request->validate(['name' => ['required', 'string', 'max:100', Rule::unique('sales_zones')->where('company_name', $company)]]);

        return response()->json(SalesZone::query()->create([...$data, 'company_name' => $company])->only('id', 'name'), 201);
    }

    public function update(Request $request, int $zone): JsonResponse
    {
        $company = $this->access->company($request, 'sales-zones.manage');
        $zone = SalesZone::query()->where('company_name', $company)->findOrFail($zone);
        $zone->update($request->validate(['name' => ['required', 'string', 'max:100', Rule::unique('sales_zones')->where('company_name', $company)->ignore($zone->id)]]));

        return response()->json($zone->only('id', 'name'));
    }

    public function destroy(Request $request, int $zone): Response
    {
        $zone = SalesZone::query()->where('company_name', $this->access->company($request, 'sales-zones.manage'))->findOrFail($zone);
        abort_if($zone->areas()->exists(), 422, 'Remove or move its locations first.');
        $zone->delete();

        return response()->noContent();
    }

    public function storeArea(Request $request): JsonResponse
    {
        $area = SalesArea::query()->create($this->areaData($request));

        return response()->json($area->only('id', 'name', 'sales_zone_id'), 201);
    }

    public function updateArea(Request $request, int $area): JsonResponse
    {
        $area = SalesArea::query()->ofCompany($this->access->company($request, 'sales-zones.manage'))->findOrFail($area);
        $area->update($this->areaData($request, $area));

        return response()->json($area->only('id', 'name', 'sales_zone_id'));
    }

    /**
     * Puts locations without a zone in one, or takes locations out of theirs.
     * Their salesman, customers and history stay with them.
     */
    public function zoneAreas(Request $request): Response
    {
        $company = $this->access->company($request, 'sales-zones.manage');
        $data = $request->validate([
            'area_ids' => ['required', 'array', 'max:500'],
            'area_ids.*' => ['integer', 'distinct'],
            'sales_zone_id' => ['present', 'nullable', 'integer', Rule::exists('sales_zones', 'id')->where('company_name', $company)],
        ]);

        DB::transaction(function () use ($company, $data): void {
            $areas = SalesArea::query()->ofCompany($company)->orderBy('id')->lockForUpdate()->findMany($data['area_ids']);
            abort_if($areas->count() !== count($data['area_ids']), 404);

            if ($data['sales_zone_id'] !== null) {
                $placed = $areas->firstWhere('sales_zone_id', '!=', null);
                abort_if($placed !== null, 422, "{$placed?->name} is in {$placed?->zoneName()} already. Load the page again.");

                // The sheet the zones came from has a few names twice.
                $names = SalesArea::query()->where('sales_zone_id', $data['sales_zone_id'])->pluck('name')
                    ->concat($areas->pluck('name'))
                    ->map(fn (string $name): string => mb_strtolower($name));
                abort_if($names->duplicates()->isNotEmpty(), 422, 'A zone cannot have two locations named '.mb_strtoupper((string) $names->duplicates()->first()).'. Rename one first.');
            }

            SalesArea::query()->whereKey($areas->modelKeys())->update(['sales_zone_id' => $data['sales_zone_id']]);
        });

        return response()->noContent();
    }

    public function destroyArea(Request $request, int $area): Response
    {
        $area = SalesArea::query()->ofCompany($this->access->company($request, 'sales-zones.manage'))->findOrFail($area);
        abort_if($area->customers()->exists() || $area->assignments()->exists(), 422, 'This location has a history of salesmen or customers, so it cannot be removed.');
        $area->delete();

        return response()->noContent();
    }

    /**
     * A name is used once in all the zones, however it is spaced or
     * capitalised. The sheet the zones came from has a few twice: those can
     * still be moved.
     *
     * @return array{name: string, sales_zone_id: int|null}
     */
    private function areaData(Request $request, ?SalesArea $area = null): array
    {
        $company = $this->access->company($request, 'sales-zones.manage');

        $key = fn (string $name): string => preg_replace('/[^\pL\pN]+/u', '', mb_strtolower($name));
        $unused = function (string $attribute, mixed $name, Closure $fail) use ($company, $area, $key): void {
            if (! is_string($name) || ($area !== null && $key($area->name) === $key($name))) {
                return;
            }
            $same = SalesArea::query()->ofCompany($company)->with('zone')->get()
                ->first(fn (SalesArea $other): bool => $other->id !== $area?->id && $key($other->name) === $key($name));
            if ($same !== null) {
                $fail("{$same->name} is already a location, in {$same->zoneName()}.");
            }
        };

        return $request->validate([
            // One without a zone can be renamed and still wait for it.
            'sales_zone_id' => [$area !== null && $area->sales_zone_id === null ? 'nullable' : 'required', 'integer', Rule::exists('sales_zones', 'id')->where('company_name', $company)],
            'name' => ['required', 'string', 'max:100', Rule::unique('sales_areas')->where('sales_zone_id', $request->integer('sales_zone_id'))->ignore($area?->id), $unused],
        ]);
    }

    /**
     * What the customers of each location were credited with, whoever
     * collected it, by the location they were in on the day.
     *
     * @param  Collection<string, Collection<int, SalesAreaCustomer>>  $places
     * @return Collection<int, float>
     */
    private function recovery(string $company, Carbon $month, Collection $places): Collection
    {
        if ($places->isEmpty()) {
            return collect();
        }

        return $this->reader->receipts($company, $month, $month->copy()->endOfMonth())
            ->flatMap(fn (array $receipt): array => array_map(fn (array $line): array => [
                'area' => $this->areaOn($places, $line['customer'], $receipt['date']),
                'amount' => $line['amount'],
            ], $receipt['lines']))
            ->whereNotNull('area')
            ->groupBy('area')
            ->map(fn (Collection $lines): float => $lines->sum('amount'));
    }

    /**
     * What the customers of each location bought, less returns, by the location
     * they were in on the day.
     *
     * @param  Collection<string, Collection<int, SalesAreaCustomer>>  $places
     * @return Collection<int, float>
     */
    private function sales(string $company, Carbon $month, Collection $places): Collection
    {
        if ($places->isEmpty()) {
            return collect();
        }

        return $this->months->sold($company, $month, $month->copy()->endOfMonth())
            ->map(fn (array $row): array => [...$row, 'area' => $this->areaOn($places, $row['customer'], $row['date'])])
            ->whereNotNull('area')
            ->groupBy('area')
            ->map(fn (Collection $rows): float => $rows->sum('amount'));
    }

    /** @param  Collection<string, Collection<int, SalesAreaCustomer>>  $places */
    private function areaOn(Collection $places, string $customer, string $date): ?int
    {
        return $places->get(mb_strtoupper($customer))
            ?->first(fn (SalesAreaCustomer $place): bool => SalesAreaCovers::holds($place, $date))?->sales_area_id;
    }

    /**
     * @return array{id: int, salesman: string, from_date: string, to_date: string}|null
     */
    private function cover(?SalesAreaAssignment $cover): ?array
    {
        return $cover === null ? null : [
            'id' => $cover->id, 'salesman' => $cover->salesman,
            'from_date' => $cover->from_date->toDateString(), 'to_date' => $cover->to_date->toDateString(),
        ];
    }
}
