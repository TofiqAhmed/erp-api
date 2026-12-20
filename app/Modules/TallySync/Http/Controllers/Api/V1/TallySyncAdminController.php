<?php

namespace App\Modules\TallySync\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Access\Services\PermissionResolver;
use App\Modules\TallySync\Models\TallyMaster;
use App\Modules\TallySync\Models\TallySyncBatch;
use App\Modules\TallySync\Models\TallySyncEvent;
use App\Modules\TallySync\Models\TallySyncState;
use App\Modules\TallySync\Models\TallyVoucher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * What the Tally sync is doing, for the admin panel. Super Admin only, like
 * the activity log. Read-only: nothing here changes sync data.
 */
class TallySyncAdminController extends Controller
{
    /** The agent reports every poll (about 90 s); this long without one means it is down. */
    private const ONLINE_WITHIN_MINUTES = 5;

    public function overview(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $company = $this->company($request);

        if ($company === null) {
            return response()->json(['company_name' => null]);
        }

        $states = TallySyncState::query()->where('company_name', $company)->get()->keyBy('stream');
        $agent = $states[TallySyncController::STREAM_AGENT] ?? null;

        $vouchers = TallyVoucher::query()->where('company_name', $company);
        $voucherSummary = (clone $vouchers)->selectRaw(
            'COUNT(*) as total, SUM(deleted_in_tally) as deleted, SUM(is_cancelled) as cancelled, MIN(voucher_date) as first_date, MAX(voucher_date) as last_date',
        )->first();

        $recentDays = (clone $vouchers)
            ->where('deleted_in_tally', false)
            ->where('voucher_date', '>=', now()->subDays(13)->toDateString())
            ->groupBy('voucher_date')
            ->orderByDesc('voucher_date')
            ->get(['voucher_date', DB::raw('COUNT(*) as voucher_count'), DB::raw('SUM(amount) as amount_total')]);

        $masters = TallyMaster::query()
            ->where('company_name', $company)
            ->groupBy('entity')
            ->orderBy('entity')
            ->get(['entity', DB::raw('COUNT(*) as total'), DB::raw('SUM(deleted_in_tally) as deleted')]);

        $since = now()->subDay();
        $batches = TallySyncBatch::query()->where('company_name', $company)->where('received_at', '>=', $since);

        return response()->json([
            'company_name' => $company,
            'agent' => [
                'last_seen_at' => $agent?->last_synced_at,
                'online' => $agent?->last_synced_at?->gt(now()->subMinutes(self::ONLINE_WITHIN_MINUTES)) ?? false,
                'last_error' => $agent?->last_error,
                'details' => $agent?->details,
            ],
            'masters_state' => $this->streamState($states[TallySyncState::STREAM_MASTERS] ?? null),
            'vouchers_state' => $this->streamState($states[TallySyncState::STREAM_VOUCHERS] ?? null),
            'vouchers' => [
                'total' => (int) $voucherSummary->total,
                'deleted_in_tally' => (int) $voucherSummary->deleted,
                'cancelled' => (int) $voucherSummary->cancelled,
                'first_date' => $voucherSummary->first_date,
                'last_date' => $voucherSummary->last_date,
            ],
            'masters' => $masters->map(fn (TallyMaster $row): array => [
                'entity' => $row->entity,
                'total' => (int) $row->total,
                'deleted_in_tally' => (int) $row->deleted,
            ])->all(),
            'recent_days' => $recentDays->map(fn (TallyVoucher $row): array => [
                'date' => $row->voucher_date->toDateString(),
                'count' => (int) $row->voucher_count,
                'amount_total' => (string) $row->amount_total,
            ])->all(),
            'last_24h' => [
                'batches' => (clone $batches)->count(),
                'records' => (int) (clone $batches)->sum('record_count'),
                'last_batch_at' => TallySyncBatch::query()->where('company_name', $company)->max('received_at'),
            ],
        ]);
    }

    /**
     * The agent's own log lines, newest first.
     */
    public function events(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $filters = $request->validate(['level' => ['nullable', 'in:info,warn,error']]);
        $company = $this->company($request);

        $events = TallySyncEvent::query()
            ->where('company_name', $company ?? '')
            ->when($filters['level'] ?? null, fn ($query, string $level) => $query->where('level', $level))
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->paginate(50);

        return response()->json([
            'data' => collect($events->items())->map(fn (TallySyncEvent $event): array => [
                'id' => $event->id,
                'level' => $event->level,
                'message' => $event->message,
                'occurred_at' => $event->occurred_at,
            ]),
            'current_page' => $events->currentPage(),
            'last_page' => $events->lastPage(),
            'total' => $events->total(),
        ]);
    }

    /**
     * The most recent batches the ERP accepted from the agent.
     */
    public function batches(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $batches = TallySyncBatch::query()
            ->where('company_name', $this->company($request) ?? '')
            ->orderByDesc('id')
            ->paginate(25);

        return response()->json([
            'data' => collect($batches->items())->map(fn (TallySyncBatch $batch): array => [
                'id' => $batch->id,
                'entity' => $batch->entity,
                'record_count' => $batch->record_count,
                'received_at' => $batch->received_at,
            ]),
            'current_page' => $batches->currentPage(),
            'last_page' => $batches->lastPage(),
            'total' => $batches->total(),
        ]);
    }

    private function authorizeAdmin(Request $request): void
    {
        abort_unless($request->user()->hasRole(PermissionResolver::SUPER_ADMIN), 403);
    }

    /**
     * The company the agent reports for: the one that sent a heartbeat most
     * recently, else any company holding data.
     */
    private function company(Request $request): ?string
    {
        $validated = $request->validate(['company_name' => ['nullable', 'string', 'max:255']]);

        if (! empty($validated['company_name'])) {
            return $validated['company_name'];
        }

        return TallySyncState::query()->orderByDesc('last_synced_at')->value('company_name');
    }

    /**
     * @return array{last_alter_id: int, last_synced_at: mixed, last_error: ?string}
     */
    private function streamState(?TallySyncState $state): array
    {
        return [
            'last_alter_id' => $state->last_alter_id ?? 0,
            'last_synced_at' => $state?->last_synced_at,
            'last_error' => $state?->last_error,
        ];
    }
}
