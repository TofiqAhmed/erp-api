<?php

namespace App\Modules\Sales\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Reporting\Services\CommissionBasis;
use App\Modules\Sales\Models\SalesArea;
use App\Modules\Sales\Models\SalesAreaAssignment;
use App\Modules\Sales\Services\SalesAreaBook;
use App\Modules\Sales\Services\SalesAreaCovers;
use App\Modules\Sales\Services\SalesZoneAccess;
use App\Modules\TallySync\Services\TallyCustomerGroups;
use App\Modules\TallySync\Services\TallyRecoveryReader;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/**
 * Whose each location is and was, and who covered it: the history, and what
 * adds to it.
 */
class SalesAreaAssignmentController extends Controller
{
    public function __construct(
        private readonly SalesZoneAccess $access,
        private readonly SalesAreaBook $book,
        private readonly TallyCustomerGroups $groups,
        private readonly TallyRecoveryReader $reader,
        private readonly SalesAreaCovers $covers,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $company = $this->access->company($request, 'sales-zones.view', 'sales-zones.manage', 'sales-zones.assign');
        $today = today()->toDateString();

        return response()->json(['assignments' => SalesAreaAssignment::query()
            ->whereHas('area', fn ($area) => $area->ofCompany($company))
            ->with(['area.zone', 'creator:id,name', 'closer:id,name'])
            ->orderByDesc('from_date')
            ->orderByDesc('id')
            ->get()
            ->map(fn (SalesAreaAssignment $row): array => [
                'id' => $row->id,
                'zone' => $row->area->zoneName(),
                'area_id' => $row->sales_area_id,
                'area' => $row->area->name,
                'salesman' => $row->salesman,
                'covers_for' => $row->covers_for,
                'from_date' => $row->from_date->toDateString(),
                'to_date' => $row->to_date?->toDateString(),
                'status' => match (true) {
                    $row->cancelled => 'cancelled',
                    $row->from_date->toDateString() > $today => 'upcoming',
                    $row->to_date !== null && $row->to_date->toDateString() < $today => 'ended',
                    default => 'active',
                },
                'notes' => $row->notes,
                'created_by' => $row->creator?->name,
                'created_at' => $row->created_at?->toIso8601String(),
                'closed_by' => $row->closer?->name,
                'closed_at' => $row->closed_at?->toIso8601String(),
            ])]);
    }

    public function store(Request $request): Response
    {
        [$areas, $data] = $this->validated($request, ['from_date' => ['required', 'date_format:Y-m-d']]);
        $this->book->assign($areas, $data['salesman'], Carbon::parse($data['from_date']), $data['notes'] ?? null, $request->user());

        return response()->noContent();
    }

    public function cover(Request $request): Response
    {
        [$areas, $data] = $this->validated($request, [
            'from_date' => ['required', 'date_format:Y-m-d'],
            'to_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:from_date'],
        ]);
        $this->book->cover($areas, $data['salesman'], Carbon::parse($data['from_date']), Carbon::parse($data['to_date']), $data['notes'] ?? null, $request->user());

        return response()->noContent();
    }

    /**
     * What came in from the covered locations on the days of a leave, in the
     * name of the one away or of who covered: every payment, with its customer. One leave is a cover for each location, begun together.
     */
    public function recovery(Request $request, int $cover): JsonResponse
    {
        $company = $this->access->company($request, 'sales-zones.view', 'sales-zones.manage', 'sales-zones.assign');
        $of = SalesAreaAssignment::query()->covers()->where('cancelled', false)
            ->whereHas('area', fn ($area) => $area->ofCompany($company));
        $cover = (clone $of)->findOrFail($cover);
        $leave = $of->where($cover->only('salesman', 'covers_for'))
            ->whereDate('from_date', $cover->from_date)
            ->with(['area.zone', 'area' => fn ($area) => $area->withCount('customers')])
            ->orderBy('sales_area_id')
            ->get();

        $accounts = $this->groups->accountNumbers($company);
        $to = $leave->max('to_date');
        $rows = $this->covers->collected($company, $leave, $this->reader->receipts($company, $cover->from_date, $to));

        return response()->json([
            'salesman' => $cover->salesman,
            'covers_for' => $cover->covers_for,
            'from_date' => $cover->from_date->toDateString(),
            'to_date' => $to->toDateString(),
            'areas' => $leave->map(fn (SalesAreaAssignment $one): array => [
                'zone' => $one->area->zoneName(), 'area' => $one->area->name, 'customers' => $one->area->customers_count,
            ]),
            'receipts' => $rows->sortByDesc('date')->values()->map(fn (array $row): array => [
                'date' => $row['date'], 'zone' => $row['zone'], 'area' => $row['area'],
                'customer' => $row['customer'], 'account_no' => $accounts[$row['customer']] ?? null,
                'receipt_no' => $row['receipt_no'], 'voucher_number' => $row['voucher_number'], 'mode' => $row['mode'],
                'in_name_of' => $row['salesman'],
                'recovery' => round(CommissionBasis::collected($row), 2),
            ]),
        ]);
    }

    /**
     * With an earlier last day, or without one to cancel the cover.
     */
    public function endCover(Request $request, int $cover): Response
    {
        $company = $this->access->company($request, 'sales-zones.assign');
        $cover = SalesAreaAssignment::query()->covers()->where('cancelled', false)
            ->whereHas('area', fn ($area) => $area->ofCompany($company))
            ->findOrFail($cover);
        $last = $request->validate([
            'last_day' => ['present', 'nullable', 'date_format:Y-m-d', 'after_or_equal:'.$cover->from_date->toDateString(), 'before_or_equal:'.$cover->to_date->toDateString()],
        ])['last_day'];
        $this->book->endCover($cover, $last === null ? null : Carbon::parse($last), $request->user());

        return response()->noContent();
    }

    /**
     * Takes a cover written by mistake out of the history too, also a
     * cancelled one. A salesman's own days cannot be deleted.
     */
    public function destroyCover(Request $request, int $cover): Response
    {
        $company = $this->access->company($request, 'sales-zones.delete-covers');
        SalesAreaAssignment::query()->covers()
            ->whereHas('area', fn ($area) => $area->ofCompany($company))
            ->findOrFail($cover)
            ->delete();

        return response()->noContent();
    }

    /**
     * @param  array<string, list<string>>  $rules
     * @return array{0: Collection<int, SalesArea>, 1: array<string, mixed>}
     */
    private function validated(Request $request, array $rules): array
    {
        $company = $this->access->company($request, 'sales-zones.assign');
        $this->groups->load($company);
        $data = $request->validate([
            'area_ids' => ['required', 'array', 'max:500'],
            'area_ids.*' => ['integer', 'distinct'],
            'salesman' => ['required', 'string', Rule::in($this->groups->salesmen())],
            'notes' => ['nullable', 'string', 'max:500'],
            ...$rules,
        ]);
        $areas = SalesArea::query()->ofCompany($company)->findMany($data['area_ids']);
        abort_if($areas->count() !== count($data['area_ids']), 404);

        return [$areas, $data];
    }
}
