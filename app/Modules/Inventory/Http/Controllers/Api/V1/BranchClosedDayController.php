<?php

namespace App\Modules\Inventory\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Access\Services\ScopeResolver;
use App\Modules\Inventory\Models\BranchClosedDay;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BranchClosedDayController extends Controller
{
    /**
     * Longest run of closed days that can be added in one go (e.g. Eid).
     */
    private const MAX_DAYS = 31;

    public function __construct(private readonly ScopeResolver $scopeResolver) {}

    /**
     * Mark a day, or a run of days, as closed for a branch so no sales upload
     * is expected for them. Fridays are always closed already and are skipped,
     * as are days already marked.
     */
    public function store(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('inventory.receive'), 403);

        $data = $request->validate([
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'from' => ['required', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $this->ensureBranchIsAccessible($request, (int) $data['branch_id']);

        $from = Carbon::parse($data['from'])->startOfDay();
        $to = Carbon::parse($data['to'] ?? $data['from'])->startOfDay();

        abort_if($from->diffInDays($to) >= self::MAX_DAYS, 422, 'You can close at most '.self::MAX_DAYS.' days at a time.');

        $created = [];

        foreach (CarbonPeriod::create($from, $to) as $day) {
            if ($day->isFriday()) {
                continue;
            }

            $closedDay = BranchClosedDay::query()->firstOrCreate(
                ['branch_id' => $data['branch_id'], 'closed_date' => $day->toDateString()],
                ['reason' => $data['reason'] ?? null, 'created_by' => $request->user()->id],
            );

            if ($closedDay->wasRecentlyCreated) {
                $created[] = $closedDay->closed_date->toDateString();
            }
        }

        return response()->json(['created' => $created], 201);
    }

    public function destroy(Request $request, BranchClosedDay $closedDay): JsonResponse
    {
        abort_unless($request->user()->can('inventory.receive'), 403);
        $this->ensureBranchIsAccessible($request, $closedDay->branch_id);

        $closedDay->delete();

        return response()->json(status: 204);
    }

    private function ensureBranchIsAccessible(Request $request, int $branchId): void
    {
        $allowed = $this->scopeResolver->accessibleBranchIds($request->user());

        abort_if($allowed !== null && ! in_array($branchId, $allowed, true), 403, 'You can only manage closed days for your own branches.');
    }
}
