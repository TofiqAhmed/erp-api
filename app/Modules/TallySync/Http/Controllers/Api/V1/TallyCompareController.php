<?php

namespace App\Modules\TallySync\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\TallySync\Models\TallySyncRequest;
use App\Modules\TallySync\Services\TallyCompareService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The ERP set against Tally for a range of days. An admin asks for it as a request of kind "compare", the on-site
 * agent sends a light list of Tally's vouchers, and what differs is kept here until the next comparison.
 */
class TallyCompareController extends Controller
{
    /** The most vouchers in one list from the agent (a week holds about 2,500). */
    private const MAX_LISTED = 20000;

    private const SORTS = [
        'status' => 'status', 'date' => 'date', 'type' => 'voucher_type', 'number' => 'voucher_number', 'party' => 'party_ledger',
        'tally_date' => 'tally_date', 'erp_date' => 'erp_date', 'tally_amount' => 'tally_amount', 'erp_amount' => 'erp_amount',
    ];

    public function __construct(private readonly TallyCompareService $compare) {}

    // ---- agent (sync token) ----------------------------------------------------------------

    /**
     * Every voucher Tally lists on some days of a comparison.
     */
    public function listing(Request $request, TallySyncRequest $syncRequest): JsonResponse
    {
        $data = $request->validate([
            'company_name' => ['required', 'string', Rule::in([$syncRequest->company_name])],
            'from' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.$syncRequest->from_date->toDateString()],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from', 'before_or_equal:'.$syncRequest->to_date->toDateString()],
            'vouchers' => ['present', 'array', 'max:'.self::MAX_LISTED],
        ]);
        abort_unless($syncRequest->kind === TallySyncRequest::COMPARE, 422, 'This request is not a comparison.');

        if (! $syncRequest->isOpen()) {
            return response()->json(['data' => ['status' => $syncRequest->status]]);
        }

        $listed = [];
        foreach ($data['vouchers'] as $index => $voucher) {
            $listed[] = $this->checked($voucher, $data['from'], $data['to'])
                ?? throw ValidationException::withMessages(["vouchers.{$index}" => 'This voucher cannot be read.']);
        }

        return response()->json(['data' => [
            'status' => $syncRequest->status,
            ...$this->compare->compare($syncRequest, $data['from'], $data['to'], $listed),
        ]]);
    }

    /**
     * By hand: Laravel's wildcard rules take many seconds on thousands of rows.
     *
     * @return array{guid: string, alter_id: int, date: string, voucher_type: string, voucher_number: ?string, party_ledger: ?string, amount: string}|null
     */
    private function checked(mixed $voucher, string $from, string $to): ?array
    {
        $text = fn (string $key): ?string => is_string($voucher[$key] ?? null) && $voucher[$key] !== '' ? mb_substr($voucher[$key], 0, 255) : null;

        if (! is_array($voucher) || ! is_int($voucher['alter_id'] ?? null) || $text('guid') === null || $text('voucher_type') === null) {
            return null;
        }
        $date = $text('date') ?? '';
        $amount = $text('amount') ?? '0';
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $date < $from || $date > $to || ! preg_match('/^\d{1,15}(\.\d+)?$/', $amount)) {
            return null;
        }

        return [
            'guid' => $text('guid'), 'alter_id' => $voucher['alter_id'], 'date' => $date, 'voucher_type' => $text('voucher_type'),
            'voucher_number' => $text('voucher_number'), 'party_ledger' => $text('party_ledger'), 'amount' => $amount,
        ];
    }

    // ---- admin (Super Admin or tally-sync.access, user login) ----------------------------

    /**
     * The result so far: what differs by status, and every day and voucher type.
     */
    public function show(Request $request, TallySyncRequest $syncRequest): JsonResponse
    {
        $this->authorizeCompare($request, $syncRequest);

        return response()->json([
            // For the time left on screen: the user's own clock may be off.
            'now' => now(),
            'request' => $syncRequest->load('requester:id,name'),
            'summary' => $this->compare->summary($syncRequest),
            'days' => $this->compare->dayRows($syncRequest),
            'days_to_fix' => count($this->compare->daysToFix($syncRequest)),
            'fix' => TallySyncRequest::query()->where('fixes_request_id', $syncRequest->id)
                ->where('kind', TallySyncRequest::FETCH)->latest('id')->first(),
        ]);
    }

    public function vouchers(Request $request, TallySyncRequest $syncRequest): JsonResponse
    {
        $this->authorizeCompare($request, $syncRequest);

        $filters = $request->validate([
            'status' => ['nullable', Rule::in(TallyCompareService::STATUSES)],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'voucher_type' => ['nullable', 'string', 'max:255'],
            'search' => ['nullable', 'string', 'max:255'],
            'sort' => ['nullable', Rule::in(array_keys(self::SORTS))],
            'direction' => ['nullable', 'in:asc,desc'],
        ]);
        $column = self::SORTS[$filters['sort'] ?? 'date'];
        $direction = $filters['direction'] ?? 'desc';

        return response()->json($this->compare->differences($syncRequest)
            ->when($filters['status'] ?? null, fn ($query, string $status) => $query->where('status', $status))
            ->when($filters['from'] ?? null, fn ($query, string $from) => $query->where('date', '>=', $from))
            ->when($filters['to'] ?? null, fn ($query, string $to) => $query->where('date', '<=', $to))
            ->when($filters['voucher_type'] ?? null, fn ($query, string $type) => $query->where('voucher_type', $type))
            ->when($filters['search'] ?? null, fn ($query, string $search) => $query->where(
                fn ($match) => $match->where('voucher_number', 'like', "%{$search}%")->orWhere('party_ledger', 'like', "%{$search}%"),
            ))
            // Voucher numbers are text: the shorter first puts 9 before 10.
            ->when($column === 'voucher_number', fn ($query) => $query->orderByRaw('LENGTH(voucher_number) '.($direction === 'asc' ? 'asc' : 'desc')))
            ->orderBy($column, $direction)->orderBy('id', $direction)
            ->paginate(50, [
                'id', 'status', 'date', 'voucher_type', 'voucher_number', 'party_ledger',
                'tally_date', 'erp_date', 'tally_amount', 'erp_amount', 'erp_voucher_id',
            ]));
    }

    /**
     * Ask the agent to read the differing days again, and then to compare the same range once more.
     */
    public function fix(Request $request, TallySyncRequest $syncRequest): JsonResponse
    {
        $this->authorizeCompare($request, $syncRequest);
        $validated = $request->validate(['run_at' => ['required', Rule::in([TallySyncRequest::RUN_NOW, TallySyncRequest::RUN_AT_NIGHT])]]);

        abort_if($syncRequest->isOpen(), 422, 'This comparison has not finished yet.');
        $days = $this->compare->daysToFix($syncRequest);
        abort_if($days === [], 422, 'Nothing differs, so there is nothing to fix.');

        $created = DB::transaction(function () use ($request, $syncRequest, $validated, $days): TallySyncRequest {
            TallySyncRequest::query()->whereKey($syncRequest->id)->lockForUpdate()->first();
            abort_if(
                TallySyncRequest::query()->where('fixes_request_id', $syncRequest->id)
                    ->whereIn('status', [TallySyncRequest::PENDING, TallySyncRequest::RUNNING])->exists(),
                422,
                'These days are already being read again.',
            );

            $common = [
                'company_name' => $syncRequest->company_name,
                'tally_company' => $syncRequest->tally_company,
                'run_at' => $validated['run_at'],
                'status' => TallySyncRequest::PENDING,
                'fixes_request_id' => $syncRequest->id,
                'requested_by' => $request->user()->id,
            ];
            $fix = TallySyncRequest::query()->create([
                ...$common, 'kind' => TallySyncRequest::FETCH, 'from_date' => $days[0], 'to_date' => end($days),
                'days' => $days, 'days_total' => count($days), 'resend' => true,
            ]);
            TallySyncRequest::query()->create([
                ...$common, 'kind' => TallySyncRequest::COMPARE, 'from_date' => $syncRequest->from_date,
                'to_date' => $syncRequest->to_date, 'days_total' => $syncRequest->days_total,
            ]);

            return $fix;
        });

        return response()->json(['data' => $created->fresh()], 201);
    }

    private function authorizeCompare(Request $request, TallySyncRequest $syncRequest): void
    {
        abort_unless($request->user()->isSuperAdmin() || $request->user()->can('tally-sync.access'), 403);
        abort_unless($syncRequest->kind === TallySyncRequest::COMPARE, 404);
    }
}
