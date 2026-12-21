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

        // Per day and voucher type, summed in the database so every digit survives; the day totals are built from these rows.
        $recent = (clone $vouchers)
            ->where('deleted_in_tally', false)
            ->where('voucher_date', '>=', now()->subDays(13)->toDateString())
            ->groupBy('voucher_date', 'voucher_type')
            ->orderByDesc('voucher_date')
            ->orderBy('voucher_type')
            ->get(['voucher_date', 'voucher_type', DB::raw('COUNT(*) as voucher_count'), DB::raw('SUM(amount) as amount_total')]);

        $dayTotals = (clone $vouchers)
            ->where('deleted_in_tally', false)
            ->where('voucher_date', '>=', now()->subDays(13)->toDateString())
            ->groupBy('voucher_date')
            ->get(['voucher_date', DB::raw('COUNT(*) as voucher_count'), DB::raw('SUM(amount) as amount_total')])
            ->mapWithKeys(fn (TallyVoucher $row): array => [$row->voucher_date->toDateString() => $row]);

        $recentDays = $recent->groupBy(fn (TallyVoucher $row): string => $row->voucher_date->toDateString())
            ->map(fn ($rows, string $date): array => [
                'date' => $date,
                'count' => (int) $dayTotals[$date]->voucher_count,
                // Summed by the database as a DECIMAL, so no digit is lost to float rounding.
                'amount_total' => (string) $dayTotals[$date]->amount_total,
                'types' => $rows->map(fn (TallyVoucher $row): array => [
                    'voucher_type' => $row->voucher_type,
                    'count' => (int) $row->voucher_count,
                    'amount_total' => (string) $row->amount_total,
                ])->values()->all(),
            ])->values();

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
            'recent_days' => $recentDays->all(),
            'last_24h' => [
                'batches' => (clone $batches)->count(),
                'records' => (int) (clone $batches)->sum('record_count'),
                'by_entity' => (clone $batches)->groupBy('entity')->orderBy('entity')
                    ->get(['entity', DB::raw('COUNT(*) as batch_count'), DB::raw('SUM(record_count) as record_total')])
                    ->map(fn (TallySyncBatch $row): array => [
                        'entity' => $row->entity,
                        'batches' => (int) $row->batch_count,
                        'records' => (int) $row->record_total,
                    ])->all(),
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

        $counts = TallySyncEvent::query()
            ->where('company_name', $company ?? '')
            ->where('occurred_at', '>=', now()->subDay())
            ->groupBy('level')
            ->pluck(DB::raw('COUNT(*)'), 'level');

        return response()->json([
            'counts_24h' => [
                'info' => (int) ($counts['info'] ?? 0),
                'warn' => (int) ($counts['warn'] ?? 0),
                'error' => (int) ($counts['error'] ?? 0),
            ],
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

    /**
     * Browse the mirrored masters of one kind, with every field Tally sent.
     * Payroll lives inside other kinds in Tally: employees and employee
     * groups are cost centres, pay heads are ledgers.
     */
    public function masters(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $filters = $request->validate([
            'entity' => ['required', 'string', 'max:32'],
            'search' => ['nullable', 'string', 'max:255'],
            'only' => ['nullable', 'in:employees,employee_groups,pay_heads'],
            'deleted' => ['nullable', 'boolean'],
        ]);

        $masters = TallyMaster::query()
            ->where('company_name', $this->company($request) ?? '')
            ->where('entity', $filters['entity'])
            ->when($filters['search'] ?? null, fn ($query, string $search) => $query->where(
                fn ($match) => $match->where('name', 'like', "%{$search}%")->orWhere('parent', 'like', "%{$search}%"),
            ))
            ->when(($filters['only'] ?? null) === 'employees', fn ($query) => $query
                ->where('payload->forpayroll', 'Yes')->where('payload->isemployeegroup', '!=', 'Yes'))
            ->when(($filters['only'] ?? null) === 'employee_groups', fn ($query) => $query
                ->where('payload->forpayroll', 'Yes')->where('payload->isemployeegroup', 'Yes'))
            ->when(($filters['only'] ?? null) === 'pay_heads', fn ($query) => $query
                ->whereNotNull('payload->paytype')->whereNotIn('payload->paytype', ['', 'Not Applicable']))
            ->when(array_key_exists('deleted', $filters) && $filters['deleted'] !== null, fn ($query) => $query
                ->where('deleted_in_tally', (bool) $filters['deleted']))
            ->orderBy('name')
            ->paginate(50, ['id', 'entity', 'guid', 'alter_id', 'name', 'parent', 'opening_balance_raw', 'deleted_in_tally', 'synced_at']);

        return response()->json([
            'data' => $masters->items(),
            'current_page' => $masters->currentPage(),
            'last_page' => $masters->lastPage(),
            'total' => $masters->total(),
        ]);
    }

    public function master(Request $request, TallyMaster $master): JsonResponse
    {
        $this->authorizeAdmin($request);

        return response()->json(['data' => $master]);
    }

    /**
     * Browse the mirrored vouchers, newest first.
     */
    public function vouchers(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $filters = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'voucher_type' => ['nullable', 'string', 'max:255'],
            'search' => ['nullable', 'string', 'max:255'],
            'without_removed' => ['nullable', 'boolean'],
        ]);

        $vouchers = TallyVoucher::query()
            ->where('company_name', $this->company($request) ?? '')
            ->when($filters['from'] ?? null, fn ($query, string $from) => $query->where('voucher_date', '>=', $from))
            ->when($filters['to'] ?? null, fn ($query, string $to) => $query->where('voucher_date', '<=', $to))
            ->when($filters['voucher_type'] ?? null, fn ($query, string $type) => $query->where('voucher_type', $type))
            // The day totals leave out vouchers removed from Tally; this lets a list match them.
            ->when($filters['without_removed'] ?? false, fn ($query) => $query->where('deleted_in_tally', false))
            ->when($filters['search'] ?? null, fn ($query, string $search) => $query->where(
                fn ($match) => $match->where('voucher_number', 'like', "%{$search}%")->orWhere('party_ledger', 'like', "%{$search}%"),
            ))
            ->orderByDesc('voucher_date')
            ->orderByDesc('id')
            ->paginate(50, ['id', 'guid', 'alter_id', 'voucher_type', 'voucher_number', 'voucher_date', 'party_ledger', 'amount_raw', 'is_cancelled', 'deleted_in_tally']);

        $types = TallyVoucher::query()->where('company_name', $this->company($request) ?? '')
            ->distinct()->orderBy('voucher_type')->pluck('voucher_type');

        return response()->json([
            'data' => $vouchers->items(),
            'voucher_types' => $types,
            // Every company with vouchers in the ERP: this one, and any older year read from its own Tally company.
            'companies' => TallyVoucher::query()->distinct()->orderBy('company_name')->pluck('company_name'),
            'company_name' => $this->company($request),
            'current_page' => $vouchers->currentPage(),
            'last_page' => $vouchers->lastPage(),
            'total' => $vouchers->total(),
        ]);
    }

    public function voucher(Request $request, TallyVoucher $voucher): JsonResponse
    {
        $this->authorizeAdmin($request);

        return response()->json(['data' => $voucher]);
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
