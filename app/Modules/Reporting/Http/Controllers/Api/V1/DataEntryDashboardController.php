<?php

namespace App\Modules\Reporting\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Access\Services\ScopeResolver;
use App\Modules\ImportExport\Models\Shipment;
use App\Modules\Inventory\Models\BranchClosedDay;
use App\Modules\Inventory\Models\SaleImport;
use App\Modules\Organization\Models\Branch;
use App\Modules\Procurement\Models\PurchaseOrder;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class DataEntryDashboardController extends Controller
{
    /**
     * Days shown on the upload calendar chart.
     */
    private const CALENDAR_DAYS = 30;

    private const WEEKS = 8;

    /**
     * Closed days listed from this many days back, to this many days ahead.
     */
    private const CLOSED_LOOKBACK_DAYS = 30;

    private const CLOSED_LOOKAHEAD_DAYS = 90;

    public function __construct(private readonly ScopeResolver $scopeResolver) {}

    /**
     * What a data entry operator needs to keep on top of: which days' sales
     * haven't been uploaded yet, and how much they have keyed in themselves.
     *
     * A sales upload is expected for every day from the branch's first upload
     * up to yesterday (today's isn't due yet), except Fridays — the office is
     * shut — and any day marked closed for the branch.
     */
    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->canAny(['inventory.view', 'sales.view']), 403);

        $today = today();
        $yesterday = $today->copy()->subDay();
        $branchIds = $this->scopeResolver->accessibleBranchIds($user);

        // An operator belongs to one branch; anyone broader sees every branch they can access.
        $branches = Branch::query()
            ->when($user->branch_id !== null, fn ($q) => $q->whereKey($user->branch_id))
            ->when($user->branch_id === null && $branchIds !== null, fn ($q) => $q->whereIn('id', $branchIds))
            ->orderBy('name')
            ->get(['id', 'name', 'code']);

        $imports = SaleImport::query()->whereIn('branch_id', $branches->pluck('id'))->get(['branch_id', 'sale_date', 'created_at'])->groupBy('branch_id');
        $closed = BranchClosedDay::query()->whereIn('branch_id', $branches->pluck('id'))->orderBy('closed_date')->get()->groupBy('branch_id');

        $rows = $branches->map(fn (Branch $branch) => $this->branchRow(
            $branch,
            $imports->get($branch->id, collect()),
            $closed->get($branch->id, collect()),
            $today,
            $yesterday,
        ))->values();

        return response()->json([
            'today' => $today->toDateString(),
            'summary' => $this->summary($rows, $user->id, $today),
            'branches' => $rows,
            'weekly' => $this->weeklyActivity($user->id, $today),
        ]);
    }

    /**
     * @param  Collection<int, SaleImport>  $imports
     * @param  Collection<int, BranchClosedDay>  $closed
     * @return array<string, mixed>
     */
    private function branchRow(Branch $branch, Collection $imports, Collection $closed, Carbon $today, Carbon $yesterday): array
    {
        $uploaded = $imports->map(fn (SaleImport $import) => $import->sale_date->toDateString())->flip();
        $closedDates = $closed->map(fn (BranchClosedDay $day) => $day->closed_date->toDateString())->flip();
        $first = $imports->min('sale_date');
        $last = $imports->max('sale_date');

        $missing = [];
        $expected = 0;
        $calendar = [];

        if ($first !== null && $first->lessThanOrEqualTo($yesterday)) {
            $calendarFrom = $yesterday->copy()->subDays(self::CALENDAR_DAYS - 1);

            foreach (CarbonPeriod::create($first, $yesterday) as $day) {
                $date = $day->toDateString();
                $isClosed = $day->isFriday() || $closedDates->has($date);
                $hasUpload = $uploaded->has($date);

                if (! $isClosed) {
                    $expected++;
                }

                if (! $isClosed && ! $hasUpload) {
                    $missing[] = $date;
                }

                if ($day->greaterThanOrEqualTo($calendarFrom)) {
                    $calendar[] = [
                        'date' => $date,
                        'status' => $hasUpload ? 'uploaded' : ($isClosed ? 'closed' : 'missing'),
                    ];
                }
            }
        }

        $uploadedExpected = $expected - count($missing);

        return [
            'branch' => $branch->only(['id', 'name', 'code']),
            'first_upload_date' => $first?->toDateString(),
            'last_upload_date' => $last?->toDateString(),
            'days_since_last_upload' => $last === null ? null : (int) $last->diffInDays($today),
            'expected_days' => $expected,
            'uploaded_days' => $uploadedExpected,
            'missing_days' => count($missing),
            'coverage_pct' => $expected === 0 ? null : round($uploadedExpected / $expected * 100, 1),
            'missing_dates' => $missing,
            'calendar' => $calendar,
            'closed_days' => $closed
                ->filter(fn (BranchClosedDay $day) => $day->closed_date->between(
                    $today->copy()->subDays(self::CLOSED_LOOKBACK_DAYS),
                    $today->copy()->addDays(self::CLOSED_LOOKAHEAD_DAYS),
                ))
                ->map(fn (BranchClosedDay $day) => [
                    'id' => $day->id,
                    'date' => $day->closed_date->toDateString(),
                    'reason' => $day->reason,
                ])
                ->values(),
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function summary(Collection $rows, int $userId, Carbon $today): array
    {
        $expected = $rows->sum('expected_days');
        $uploaded = $rows->sum('uploaded_days');
        $monthStart = $today->copy()->startOfMonth();

        return [
            'missing_days' => $rows->sum('missing_days'),
            'last_upload_date' => $rows->pluck('last_upload_date')->filter()->max(),
            'days_since_last_upload' => $rows->pluck('days_since_last_upload')->filter(fn ($days) => $days !== null)->min(),
            'coverage_pct' => $expected === 0 ? null : round($uploaded / $expected * 100, 1),
            'uploads_this_month' => SaleImport::query()
                ->whereIn('branch_id', $rows->pluck('branch.id'))
                ->whereDate('sale_date', '>=', $monthStart->toDateString())
                ->count(),
            'my_orders_this_month' => PurchaseOrder::query()->where('created_by', $userId)->whereDate('created_at', '>=', $monthStart)->count(),
            'my_draft_orders' => PurchaseOrder::query()->where('created_by', $userId)->where('status', 'DRAFT')->count(),
        ];
    }

    /**
     * What this user keyed in (orders, shipments, sales uploads) per week, for
     * the last eight weeks, oldest first.
     *
     * @return array<int, array<string, mixed>>
     */
    private function weeklyActivity(int $userId, Carbon $today): array
    {
        $firstWeek = $today->copy()->startOfWeek()->subWeeks(self::WEEKS - 1);

        $perWeek = fn (Collection $dates) => $dates
            ->map(fn ($date) => Carbon::parse($date)->startOfWeek()->toDateString())
            ->countBy();

        $orders = $perWeek(PurchaseOrder::query()->where('created_by', $userId)->where('created_at', '>=', $firstWeek)->pluck('created_at'));
        $shipments = $perWeek(Shipment::query()->where('created_by', $userId)->where('created_at', '>=', $firstWeek)->pluck('created_at'));
        $uploads = $perWeek(SaleImport::query()->where('imported_by', $userId)->where('created_at', '>=', $firstWeek)->pluck('created_at'));

        return collect(range(0, self::WEEKS - 1))->map(function (int $offset) use ($firstWeek, $orders, $shipments, $uploads): array {
            $week = $firstWeek->copy()->addWeeks($offset)->toDateString();

            return [
                'week_start' => $week,
                'orders' => (int) $orders->get($week, 0),
                'shipments' => (int) $shipments->get($week, 0),
                'sales_uploads' => (int) $uploads->get($week, 0),
            ];
        })->all();
    }
}
