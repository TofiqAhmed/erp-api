<?php

namespace App\Modules\TallySync\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\TallySync\Models\TallyMaster;
use App\Modules\TallySync\Models\TallySyncBatch;
use App\Modules\TallySync\Models\TallySyncEvent;
use App\Modules\TallySync\Models\TallySyncState;
use App\Modules\TallySync\Models\TallyVoucher;
use App\Modules\TallySync\Services\TallyAgentLineUsers;
use App\Modules\TallySync\Services\TallyCompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * What the Tally sync is doing, for the admin panel. For Super Admin and
 * whoever has tally-sync.access. Read-only: nothing here changes sync data.
 */
class TallySyncAdminController extends Controller
{
    /** The agent reports every poll (about 90 s); this long without one means it is down. */
    private const ONLINE_WITHIN_MINUTES = 5;

    /** What each list can be sorted by, with the column to sort on. */
    private const EVENT_SORTS = ['when' => 'occurred_at', 'level' => 'level', 'user' => 'tally_user', 'message' => 'message'];

    private const BATCH_SORTS = ['received' => 'received_at', 'entity' => 'entity', 'records' => 'record_count'];

    private const MASTER_SORTS = ['name' => 'name', 'parent' => 'parent', 'opening' => 'opening_balance', 'change' => 'alter_id'];

    private const VOUCHER_SORTS = [
        'date' => 'voucher_date', 'type' => 'voucher_type', 'number' => 'voucher_number', 'party' => 'party_ledger', 'amount' => 'amount',
    ];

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
            'COUNT(*) as total, SUM(deleted_in_tally) as deleted, SUM(CASE WHEN is_cancelled = 1 AND deleted_in_tally = 0 THEN 1 ELSE 0 END) as cancelled, MIN(voucher_date) as first_date, MAX(voucher_date) as last_date',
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
     * The agent's own log lines and what each Tally user did, newest first unless asked otherwise.
     */
    public function events(Request $request, TallyAgentLineUsers $lineUsers): JsonResponse
    {
        $this->authorizeAdmin($request);

        $filters = $request->validate([
            'level' => ['nullable', 'in:info,warn,error'],
            'user' => ['nullable', 'string', 'max:255'],
            // Only the agent's own lines.
            'agent_only' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'search' => ['nullable', 'string', 'max:255'],
            ...$this->momentRules(),
            ...$this->sortRules(self::EVENT_SORTS),
        ]);
        $company = $this->company($request);

        $events = TallySyncEvent::query()
            ->where('company_name', $company ?? '')
            ->when($filters['level'] ?? null, fn ($query, string $level) => $query->where('level', $level))
            ->when($filters['user'] ?? null, fn ($query, string $user) => $query->where('tally_user', $user))
            ->when($filters['agent_only'] ?? false, fn ($query) => $query->whereNull('tally_user'))
            ->when($filters['search'] ?? null, fn ($query, string $search) => $query->where(
                fn ($match) => $match->where('message', 'like', "%{$search}%")->orWhere('tally_user', 'like', "%{$search}%"),
            ))
            ->tap(fn (Builder $query) => $this->betweenMoments($query, 'occurred_at', $filters))
            ->tap(fn (Builder $query) => $this->sort($query, self::EVENT_SORTS, $filters, 'when', 'desc'))
            ->paginate((int) ($filters['per_page'] ?? 50));

        $counts = TallySyncEvent::query()
            ->where('company_name', $company ?? '')
            ->where('occurred_at', '>=', now()->subDay())
            ->groupBy('level')
            ->pluck(DB::raw('COUNT(*)'), 'level');

        $behind = $lineUsers->of($company ?? '', collect($events->items()));

        return response()->json([
            'counts_24h' => [
                'info' => (int) ($counts['info'] ?? 0),
                'warn' => (int) ($counts['warn'] ?? 0),
                'error' => (int) ($counts['error'] ?? 0),
            ],
            'users' => TallySyncEvent::query()->where('company_name', $company ?? '')->whereNotNull('tally_user')
                ->distinct()->orderBy('tally_user')->pluck('tally_user'),
            'data' => collect($events->items())->map(fn (TallySyncEvent $event): array => [
                'id' => $event->id,
                'level' => $event->level,
                'message' => $event->message,
                'tally_user' => $event->tally_user,
                // On the agent's own lines: whose work it brought.
                'users' => $behind[$event->id] ?? [],
                'entity' => $event->entity,
                'occurred_at' => $event->occurred_at,
            ]),
            'current_page' => $events->currentPage(),
            'last_page' => $events->lastPage(),
            'total' => $events->total(),
        ]);
    }

    /**
     * The batches the ERP accepted from the agent, newest first unless asked otherwise.
     */
    public function batches(Request $request): JsonResponse
    {
        $this->authorizeReading($request);

        $filters = $request->validate([
            'entity' => ['nullable', 'string', 'max:32'],
            ...$this->momentRules(),
            ...$this->sortRules(self::BATCH_SORTS),
        ]);
        $company = $this->company($request) ?? '';

        $batches = TallySyncBatch::query()
            ->where('company_name', $company)
            ->when($filters['entity'] ?? null, fn ($query, string $entity) => $query->where('entity', $entity))
            ->tap(fn (Builder $query) => $this->betweenMoments($query, 'received_at', $filters))
            ->tap(fn (Builder $query) => $this->sort($query, self::BATCH_SORTS, $filters, 'received', 'desc'))
            ->paginate(25);

        return response()->json([
            'data' => collect($batches->items())->map(fn (TallySyncBatch $batch): array => [
                'id' => $batch->id,
                'entity' => $batch->entity,
                'record_count' => $batch->record_count,
                'received_at' => $batch->received_at,
            ]),
            'entities' => TallySyncBatch::query()->where('company_name', $company)->distinct()->orderBy('entity')->pluck('entity'),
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
        $this->authorizeReading($request);

        $filters = $request->validate([
            'entity' => ['required', 'string', 'max:32'],
            'search' => ['nullable', 'string', 'max:255'],
            // Exactly this one, or everything directly under this one.
            'name' => ['nullable', 'string', 'max:255'],
            'parent' => ['nullable', 'string', 'max:255'],
            'only' => ['nullable', 'in:employees,employee_groups,pay_heads'],
            'deleted' => ['nullable', 'boolean'],
            // Those one line of the activity is about.
            'event' => ['nullable', 'integer'],
            // When it first came into the ERP.
            ...$this->momentRules(),
            ...$this->sortRules(self::MASTER_SORTS),
        ]);

        $masters = TallyMaster::query()
            ->where('company_name', $this->company($request) ?? '')
            ->where('entity', $filters['entity'])
            ->when($filters['event'] ?? null, fn ($query, int|string $event) => $query->whereIn('guid', $this->eventGuids($event)))
            ->when($filters['name'] ?? null, fn ($query, string $name) => $query->where('name', $name))
            ->when($filters['parent'] ?? null, fn ($query, string $parent) => $query->where('parent', $parent))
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
            ->tap(fn (Builder $query) => $this->betweenMoments($query, 'created_at', $filters))
            ->tap(fn (Builder $query) => $this->sort($query, self::MASTER_SORTS, $filters, 'name', 'asc'))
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
        $this->authorizeReading($request);

        return response()->json(['data' => $master]);
    }

    /**
     * Browse the mirrored vouchers, newest first unless asked otherwise.
     */
    public function vouchers(Request $request): JsonResponse
    {
        $this->authorizeReading($request);

        $filters = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'voucher_type' => ['nullable', 'string', 'max:255'],
            // Exactly this party, where search finds any name holding the text.
            'party' => ['nullable', 'string', 'max:255'],
            'search' => ['nullable', 'string', 'max:255'],
            'without_removed' => ['nullable', 'boolean'],
            // Those one line of the activity is about.
            'event' => ['nullable', 'integer'],
            'status' => ['nullable', 'in:active,cancelled,removed'],
            // When it first came into the ERP.
            ...$this->momentRules(),
            ...$this->sortRules(self::VOUCHER_SORTS),
        ]);

        $vouchers = TallyVoucher::query()
            ->where('company_name', $this->company($request) ?? '')
            ->when($filters['from'] ?? null, fn ($query, string $from) => $query->where('voucher_date', '>=', $from))
            ->when($filters['to'] ?? null, fn ($query, string $to) => $query->where('voucher_date', '<=', $to))
            ->when($filters['voucher_type'] ?? null, fn ($query, string $type) => $query->where('voucher_type', $type))
            ->when($filters['party'] ?? null, fn ($query, string $party) => $query->where('party_ledger', $party))
            ->when($filters['event'] ?? null, fn ($query, int|string $event) => $query->whereIn('guid', $this->eventGuids($event)))
            // The day totals leave out vouchers removed from Tally; this lets a list match them.
            ->when($filters['without_removed'] ?? false, fn ($query) => $query->where('deleted_in_tally', false))
            ->when($filters['status'] ?? null, fn ($query, string $status) => match ($status) {
                'active' => $query->where('deleted_in_tally', false)->where('is_cancelled', false),
                'cancelled' => $query->where('deleted_in_tally', false)->where('is_cancelled', true),
                'removed' => $query->where('deleted_in_tally', true),
            })
            ->when($filters['search'] ?? null, fn ($query, string $search) => $query->where(
                fn ($match) => $match->where('voucher_number', 'like', "%{$search}%")->orWhere('party_ledger', 'like', "%{$search}%"),
            ))
            ->tap(fn (Builder $query) => $this->betweenMoments($query, 'created_at', $filters))
            ->tap(fn (Builder $query) => $this->sort($query, self::VOUCHER_SORTS, $filters, 'date', 'desc'))
            // Only the ids first: an index can sort those, without reading every voucher's payload.
            ->paginate(50, ['id']);

        $ids = $vouchers->modelKeys();
        $rows = TallyVoucher::query()
            ->findMany($ids, ['id', 'guid', 'alter_id', 'voucher_type', 'voucher_number', 'voucher_date', 'party_ledger', 'amount_raw', 'is_cancelled', 'deleted_in_tally'])
            ->sortBy(fn (TallyVoucher $voucher): int => (int) array_search($voucher->id, $ids, true))
            ->values();

        $types = TallyVoucher::query()->where('company_name', $this->company($request) ?? '')
            ->distinct()->orderBy('voucher_type')->pluck('voucher_type');

        return response()->json([
            'data' => $rows,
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
        $this->authorizeReading($request);

        return response()->json(['data' => $voucher]);
    }

    /**
     * @return list<string>
     */
    private function eventGuids(int|string $event): array
    {
        return TallySyncEvent::query()->find($event)->guids ?? [];
    }

    /**
     * @param  array<string, string>  $sorts
     * @return array<string, list<string>>
     */
    private function sortRules(array $sorts): array
    {
        return [
            'sort' => ['nullable', 'string', 'in:'.implode(',', array_keys($sorts))],
            'direction' => ['nullable', 'string', 'in:asc,desc'],
        ];
    }

    /**
     * Rows that are equal in the chosen column keep one order, so a page never repeats or skips one.
     *
     * @param  array<string, string>  $sorts
     * @param  array<string, mixed>  $filters
     */
    private function sort(Builder $query, array $sorts, array $filters, string $default, string $defaultDirection): void
    {
        $column = $sorts[$filters['sort'] ?? $default];
        $direction = $filters['direction'] ?? $defaultDirection;

        // Voucher numbers are text: the shorter first puts 9 before 10.
        if ($column === 'voucher_number') {
            $query->orderByRaw($direction === 'asc' ? 'LENGTH(voucher_number) asc' : 'LENGTH(voucher_number) desc');
        }

        $query->orderBy($column, $direction)->orderBy('id', $direction);
    }

    /**
     * Exact moments, because the admin's day starts at another hour than the server's (UTC).
     *
     * @return array<string, list<string>>
     */
    private function momentRules(): array
    {
        return ['since' => ['nullable', 'date'], 'before' => ['nullable', 'date']];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function betweenMoments(Builder $query, string $column, array $filters): void
    {
        $query
            ->when($filters['since'] ?? null, fn ($query, string $since) => $query->where($column, '>=', CarbonImmutable::parse($since)->utc()))
            ->when($filters['before'] ?? null, fn ($query, string $before) => $query->where($column, '<', CarbonImmutable::parse($before)->utc()));
    }

    /** The Tally sync report opens the vouchers, masters and batches behind its figures. */
    private function authorizeReading(Request $request): void
    {
        $user = $request->user();

        if (! $user->can('reports.tally-sync') || ! app(TallyCompanyContext::class)->canSee($user)) {
            $this->authorizeAdmin($request);
        }
    }

    private function authorizeAdmin(Request $request): void
    {
        abort_unless($request->user()->isSuperAdmin() || $request->user()->can('tally-sync.access'), 403);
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
