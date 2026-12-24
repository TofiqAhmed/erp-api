<?php

namespace App\Modules\TallySync\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\TallySync\Models\TallySyncRequest;
use App\Modules\TallySync\Models\TallySyncState;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Date ranges read from Tally on request: an admin asks for them in the ERP, the
 * on-site agent picks them up on its next poll and reports its progress day by day.
 */
class TallySyncRequestController extends Controller
{
    // ---- admin (Super Admin or tally-sync.access, user login) ----------------------------

    /** Agents from this version on can compare; an older one would take a comparison for a full read. */
    private const COMPARING_AGENT = 2;

    /** The most days one comparison may cover: a year. */
    private const MAX_COMPARE_DAYS = 366;

    /** Results of comparisons older than this are dropped. */
    private const KEEP_COMPARISONS_DAYS = 60;

    /** What the requests can be sorted by, with the column to sort on ("requester" sorts by the user's name). */
    private const SORTS = [
        'asked' => 'id', 'dates' => 'from_date', 'run_at' => 'run_at', 'progress' => 'days_done', 'vouchers' => 'vouchers_read',
        'status' => 'status', 'requester' => 'requested_by',
    ];

    /**
     * The requests (newest first unless asked otherwise), and the dates Tally holds data for (as the agent last reported them).
     */
    public function index(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);
        $company = $this->company();

        $filters = $request->validate([
            'kind' => ['nullable', Rule::in([TallySyncRequest::FETCH, TallySyncRequest::COMPARE])],
            'status' => ['nullable', Rule::in([
                TallySyncRequest::PENDING, TallySyncRequest::RUNNING, TallySyncRequest::DONE, TallySyncRequest::FAILED, TallySyncRequest::CANCELLED,
            ])],
            'run_at' => ['nullable', Rule::in([TallySyncRequest::RUN_NOW, TallySyncRequest::RUN_AT_NIGHT])],
            // Requests that cover any day of this range.
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'sort' => ['nullable', Rule::in(array_keys(self::SORTS))],
            'direction' => ['nullable', 'in:asc,desc'],
        ]);
        $sort = $filters['sort'] ?? 'asked';
        $direction = $filters['direction'] ?? 'desc';

        $requests = TallySyncRequest::query()
            ->where('company_name', $company)
            ->when($filters['kind'] ?? null, fn ($query, string $kind) => $query->where('kind', $kind))
            ->when($filters['status'] ?? null, fn ($query, string $status) => $query->where('status', $status))
            ->when($filters['run_at'] ?? null, fn ($query, string $runAt) => $query->where('run_at', $runAt))
            ->when($filters['from'] ?? null, fn ($query, string $from) => $query->whereDate('to_date', '>=', $from))
            ->when($filters['to'] ?? null, fn ($query, string $to) => $query->whereDate('from_date', '<=', $to))
            ->with('requester:id,name')
            ->when(
                $sort === 'requester',
                fn ($query) => $query->orderBy(User::query()->select('name')->whereColumn('users.id', 'tally_sync_requests.requested_by'), $direction),
                fn ($query) => $query->orderBy(self::SORTS[$sort], $direction),
            )
            ->when($sort !== 'asked', fn ($query) => $query->orderBy('id', $direction))
            ->paginate(25);

        return response()->json([
            'company_name' => $company,
            'tally' => $this->tallyDates($company),
            'companies' => $this->tallyCompanies($company),
            'can_compare' => $this->canCompare($company),
            // How long the last ones took, for telling how long the next will take.
            'pace' => [
                'compare_seconds_per_day' => $this->secondsPerDay($company, TallySyncRequest::COMPARE),
                'fetch_seconds_per_day' => $this->secondsPerDay($company, TallySyncRequest::FETCH),
            ],
            'data' => $requests->items(),
            'current_page' => $requests->currentPage(),
            'last_page' => $requests->lastPage(),
            'total' => $requests->total(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);
        $company = $this->company();
        abort_if($company === null, 422, 'The Tally agent has not reported in yet.');

        $validated = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from', 'before_or_equal:today'],
            'run_at' => ['required', Rule::in([TallySyncRequest::RUN_NOW, TallySyncRequest::RUN_AT_NIGHT])],
            'tally_company' => ['nullable', 'string', 'max:255'],
            'kind' => ['nullable', Rule::in([TallySyncRequest::FETCH, TallySyncRequest::COMPARE])],
        ]);
        $comparing = ($validated['kind'] ?? null) === TallySyncRequest::COMPARE;
        abort_if($comparing && ! $this->canCompare($company), 422, 'The agent on the Tally computer is an older version that cannot compare. Install the new one first.');

        // Another company open in Tally (an older year's books) is read under its own name.
        $companies = collect($this->tallyCompanies($company))->keyBy('name');
        $target = $validated['tally_company'] ?? $company;
        if (! $companies->has($target)) {
            throw ValidationException::withMessages(['tally_company' => "\"{$target}\" is not open in Tally. Open it in Tally, wait a minute for the agent to see it, and try again."]);
        }
        $tally = $companies[$target];
        $own = $companies[$company];
        if ($target !== $company && $own['books_from'] !== null && $validated['to'] >= $own['books_from']) {
            throw ValidationException::withMessages(['to' => "From another company, only dates before {$own['books_from']} can be read; later dates belong to {$company}."]);
        }

        if ($tally['books_from'] !== null && $validated['to'] < $tally['books_from']) {
            throw ValidationException::withMessages(['to' => "Tally has no data before {$tally['books_from']} in {$target}."]);
        }

        // Days before the company's books hold nothing: start at its first day, then count.
        $fromDate = $tally['books_from'] !== null && $validated['from'] < $tally['books_from'] ? $tally['books_from'] : $validated['from'];
        $days = (int) CarbonImmutable::parse($fromDate)->diffInDays(CarbonImmutable::parse($validated['to'])) + 1;

        $most = $comparing ? self::MAX_COMPARE_DAYS : TallySyncRequest::MAX_DAYS;
        if ($days > $most) {
            throw ValidationException::withMessages(['from' => "Ask for at most {$most} days at a time."]);
        }

        if ($comparing) {
            TallySyncRequest::query()->where('kind', TallySyncRequest::COMPARE)
                ->where('finished_at', '<', now()->subDays(self::KEEP_COMPARISONS_DAYS))->delete();
        }

        $syncRequest = TallySyncRequest::query()->create([
            'company_name' => $company,
            'tally_company' => $target,
            'kind' => $comparing ? TallySyncRequest::COMPARE : TallySyncRequest::FETCH,
            'from_date' => $fromDate,
            'to_date' => $validated['to'],
            'run_at' => $validated['run_at'],
            'status' => TallySyncRequest::PENDING,
            'days_total' => $days,
            'requested_by' => $request->user()->id,
        ]);

        return response()->json(['data' => $syncRequest->fresh('requester:id,name')], 201);
    }

    public function cancel(Request $request, TallySyncRequest $syncRequest): JsonResponse
    {
        $this->authorizeAdmin($request);
        abort_unless($syncRequest->isOpen(), 422, 'This request has already finished.');

        $syncRequest->update([
            'status' => TallySyncRequest::CANCELLED,
            'message' => 'Cancelled by '.$request->user()->name,
            'finished_at' => now(),
        ]);

        return response()->json(['data' => $syncRequest]);
    }

    // ---- agent (sync token) ----------------------------------------------------------------

    /**
     * The request the agent should work on: one it already started, else the oldest waiting one.
     *
     * An agent that can compare says so, and gets comparisons and requests for single days too; an older one would
     * read the whole range for those. By day it also asks for "now" ones only, so one kept for the night holds up nothing.
     */
    public function next(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'company_name' => ['required', 'string', 'max:255'],
            'can_compare' => ['nullable', 'boolean'],
            'now_only' => ['nullable', 'boolean'],
        ]);

        $next = TallySyncRequest::query()
            ->where('company_name', $validated['company_name'])
            ->whereIn('status', [TallySyncRequest::RUNNING, TallySyncRequest::PENDING])
            ->unless($validated['can_compare'] ?? false, fn ($query) => $query->where('kind', TallySyncRequest::FETCH)->whereNull('days'))
            ->when($validated['now_only'] ?? false, fn ($query) => $query->where('run_at', TallySyncRequest::RUN_NOW))
            ->orderByRaw('status = ? desc', [TallySyncRequest::RUNNING])
            ->orderBy('id')
            ->first(['id', 'tally_company', 'kind', 'from_date', 'to_date', 'days', 'resend', 'run_at', 'status', 'days_total', 'days_done', 'vouchers_read']);

        return response()->json(['data' => $next]);
    }

    /**
     * The agent's progress. A request the admin cancelled stays cancelled; the answer tells the agent to stop.
     */
    public function progress(Request $request, TallySyncRequest $syncRequest): JsonResponse
    {
        $validated = $request->validate([
            'company_name' => ['required', 'string', Rule::in([$syncRequest->company_name])],
            'status' => ['required', Rule::in([TallySyncRequest::RUNNING, TallySyncRequest::DONE, TallySyncRequest::FAILED])],
            'days_done' => ['required', 'integer', 'min:0', 'max:'.$syncRequest->days_total],
            'vouchers_read' => ['required', 'integer', 'min:0'],
            'message' => ['nullable', 'string', 'max:500'],
        ]);

        if ($syncRequest->isOpen()) {
            $finished = $validated['status'] !== TallySyncRequest::RUNNING;
            $syncRequest->update([
                'status' => $validated['status'],
                'days_done' => $validated['days_done'],
                'vouchers_read' => $validated['vouchers_read'],
                'message' => $validated['message'] ?? null,
                'started_at' => $syncRequest->started_at ?? now(),
                'finished_at' => $finished ? now() : null,
            ]);
        }

        return response()->json(['data' => ['status' => $syncRequest->status]]);
    }

    // ---- helpers -------------------------------------------------------------------------

    private function authorizeAdmin(Request $request): void
    {
        abort_unless($request->user()->isSuperAdmin() || $request->user()->can('tally-sync.access'), 403);
    }

    /** The company the agent reports for: the one that sent a heartbeat most recently. */
    private function company(): ?string
    {
        return TallySyncState::query()->orderByDesc('last_synced_at')->value('company_name');
    }

    /**
     * @return array{books_from: ?string, last_voucher_date: ?string}
     */
    private function tallyDates(?string $company): array
    {
        $tally = $this->agentTally($company);

        return [
            'books_from' => $this->isoDate($tally['booksFrom'] ?? null),
            'last_voucher_date' => $this->isoDate($tally['lastVoucherDate'] ?? null),
        ];
    }

    /**
     * Every company open in Tally as the agent last saw it, its own first.
     *
     * @return list<array{name: string, books_from: ?string, last_voucher_date: ?string, own: bool}>
     */
    private function tallyCompanies(?string $company): array
    {
        if ($company === null) {
            return [];
        }

        $list = [['name' => $company, ...$this->tallyDates($company), 'own' => true]];
        foreach ($this->agentTally($company)['companies'] ?? [] as $other) {
            $name = is_array($other) && is_string($other['name'] ?? null) ? $other['name'] : null;
            if ($name !== null && $name !== $company) {
                $list[] = [
                    'name' => $name,
                    'books_from' => $this->isoDate($other['booksFrom'] ?? null),
                    'last_voucher_date' => $this->isoDate($other['lastVoucherDate'] ?? null),
                    'own' => false,
                ];
            }
        }

        return $list;
    }

    /**
     * The usual time one day takes, from the last finished requests: the middle one, so a run that was paused for
     * long does not count. Short ones say little, as starting up is most of their time.
     */
    private function secondsPerDay(?string $company, string $kind): ?float
    {
        return TallySyncRequest::query()
            ->where('company_name', $company)->where('kind', $kind)->where('status', TallySyncRequest::DONE)
            ->where('days_total', '>=', $kind === TallySyncRequest::COMPARE ? 7 : 2)
            ->whereNotNull('started_at')->whereNotNull('finished_at')
            ->latest('id')->limit(9)->get(['started_at', 'finished_at', 'days_total'])
            ->map(fn (TallySyncRequest $done): float => $done->started_at->diffInSeconds($done->finished_at, true) / $done->days_total)
            ->median();
    }

    private function canCompare(?string $company): bool
    {
        return (int) ($this->agentDetails($company)['version'] ?? 0) >= self::COMPARING_AGENT;
    }

    /**
     * @return array<string, mixed>
     */
    private function agentTally(?string $company): array
    {
        $tally = $this->agentDetails($company)['tally'] ?? [];

        return is_array($tally) ? $tally : [];
    }

    /**
     * What the agent last said about itself.
     *
     * @return array<string, mixed>
     */
    private function agentDetails(?string $company): array
    {
        $details = $company === null ? null : TallySyncState::query()
            ->where('company_name', $company)
            ->where('stream', TallySyncController::STREAM_AGENT)
            ->value('details');
        $details = is_string($details) ? json_decode($details, true) : $details;

        return is_array($details) ? $details : [];
    }

    private function isoDate(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : null;
    }
}
