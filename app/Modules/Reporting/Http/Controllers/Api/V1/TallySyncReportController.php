<?php

namespace App\Modules\Reporting\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\TallySync\Http\Controllers\Api\V1\TallySyncController;
use App\Modules\TallySync\Models\TallyMaster;
use App\Modules\TallySync\Models\TallySyncBatch;
use App\Modules\TallySync\Models\TallySyncState;
use App\Modules\TallySync\Models\TallyVoucher;
use App\Modules\TallySync\Services\TallyCompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What the Tally sync has brought into the ERP for a period: by day, voucher
 * type and party, and the voucher numbers and days that are not there.
 *
 * Vouchers removed from Tally are counted apart, never in the other figures.
 * The vouchers themselves are read from the Tally Sync lists, which open with
 * this report's permission too.
 */
class TallySyncReportController extends Controller
{
    private const DEFAULT_DAYS = 30;

    private const MAX_DAYS = 366;

    private const MAX_PARTIES = 5000;

    /**
     * Tally numbers each voucher type in a row. A longer stretch without
     * numbers is taken for a new number series, not for vouchers left out.
     */
    private const LONGEST_GAP = 500;

    public function __construct(private readonly TallyCompanyContext $context) {}

    public function __invoke(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('reports.tally-sync'), 403);

        $filters = $request->validate([
            'days' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_DAYS],
            'from' => ['nullable', 'date_format:Y-m-d', 'required_with:to'],
            'to' => ['nullable', 'date_format:Y-m-d', 'required_with:from', 'after_or_equal:from'],
            'voucher_type' => ['nullable', 'string', 'max:255'],
            // The reader's own day, and the moments their period starts and ends: the server's clock is UTC.
            'today' => ['nullable', 'date_format:Y-m-d'],
            'since' => ['nullable', 'date', 'required_with:before'],
            'before' => ['nullable', 'date', 'required_with:since', 'after:since'],
        ]);

        $today = CarbonImmutable::parse($filters['today'] ?? today());
        $to = CarbonImmutable::parse($filters['to'] ?? $today);
        $from = isset($filters['from'])
            ? CarbonImmutable::parse($filters['from'])
            : $to->subDays(($filters['days'] ?? self::DEFAULT_DAYS) - 1);
        abort_if($from->diffInDays($to) >= self::MAX_DAYS, 422, 'Pick a period of one year or less.');

        $company = $this->context->tallyCompany();

        // Users of another company, and every user before Tally first reports, see nothing.
        if ($company === null || ! $this->context->canSee($request->user())) {
            return response()->json(['period' => null]);
        }

        $type = $filters['voucher_type'] ?? null;
        $vouchers = fn (): Builder => TallyVoucher::query()
            ->where('company_name', $company)
            ->whereBetween('voucher_date', [$from->toDateString(), $to->toDateString()])
            ->when($type, fn ($query, string $type) => $query->where('voucher_type', $type));

        $cells = $vouchers()->toBase()
            ->groupBy('voucher_date', 'voucher_type')
            ->get([
                'voucher_date', 'voucher_type',
                DB::raw('SUM(CASE WHEN deleted_in_tally = 0 THEN 1 ELSE 0 END) as vouchers'),
                DB::raw('SUM(CASE WHEN deleted_in_tally = 0 THEN amount ELSE 0 END) as amount'),
                DB::raw('SUM(CASE WHEN deleted_in_tally = 0 AND is_cancelled = 1 THEN 1 ELSE 0 END) as cancelled'),
                DB::raw('SUM(CASE WHEN deleted_in_tally = 1 THEN 1 ELSE 0 END) as removed'),
            ])
            ->map(fn (object $row): array => [
                'date' => substr($row->voucher_date, 0, 10),
                'voucher_type' => $row->voucher_type,
                'vouchers' => (int) $row->vouchers,
                'amount' => round((float) $row->amount, 2),
                'cancelled' => (int) $row->cancelled,
                'removed' => (int) $row->removed,
            ]);

        $days = $this->days($cells, $from, $to, $today);
        $missing = $this->missingNumbers($company, $type, $from, $to);
        $parties = $vouchers()->toBase()
            ->where('deleted_in_tally', false)
            ->whereNotNull('party_ledger')->where('party_ledger', '!=', '')
            ->groupBy('party_ledger')
            ->orderByDesc('vouchers')->orderBy('party_ledger')
            ->get([
                'party_ledger', DB::raw('COUNT(*) as vouchers'), DB::raw('COUNT(DISTINCT voucher_type) as voucher_types'),
                DB::raw('MIN(voucher_date) as first_date'), DB::raw('MAX(voucher_date) as last_date'),
            ]);
        $agent = TallySyncState::query()->where('company_name', $company)->where('stream', TallySyncController::STREAM_AGENT)->first();
        $gaps = $missing->where('kind', 'gap');

        return response()->json([
            'period' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'days' => (int) $from->diffInDays($to) + 1,
                'latest_voucher' => $this->latestVoucher($company),
                'agent_last_seen_at' => $agent?->last_synced_at,
            ],
            'summary' => [
                'vouchers' => $cells->sum('vouchers'),
                'cancelled' => $cells->sum('cancelled'),
                'removed' => $cells->sum('removed'),
                'voucher_types' => $cells->where('vouchers', '>', 0)->unique('voucher_type')->count(),
                'parties' => $parties->count(),
                // Today may still get its first voucher.
                'days_without' => $days->filter(fn (array $day): bool => $day['vouchers'] === 0 && $day['date'] < $today->toDateString())->count(),
                'missing_numbers' => $gaps->sum('count'),
                'missing_ranges' => $gaps->count(),
            ],
            'days' => $days,
            'voucher_types' => $this->types($cells, $gaps),
            'parties' => $parties->take(self::MAX_PARTIES)->map(fn (object $row): array => [
                'party' => $row->party_ledger,
                'vouchers' => (int) $row->vouchers,
                'voucher_types' => (int) $row->voucher_types,
                'first_date' => substr($row->first_date, 0, 10),
                'last_date' => substr($row->last_date, 0, 10),
            ])->values(),
            'missing' => $missing->values(),
            'masters' => $this->masters($company),
            'uploads' => $this->uploads(
                $company,
                CarbonImmutable::parse($filters['since'] ?? $from)->utc(),
                CarbonImmutable::parse($filters['before'] ?? $to->addDay())->utc(),
            ),
            'voucher_type_options' => TallyVoucher::query()->where('company_name', $company)->distinct()->orderBy('voucher_type')->pluck('voucher_type'),
        ]);
    }

    /**
     * What the agent sent between two moments, by kind, whatever the dates on
     * the vouchers. A record can arrive again when it changes in Tally or its
     * dates are fetched again, so those the ERP did not hold are counted apart.
     *
     * Every kind that ever came is listed, so a kind with nothing shows 0.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function uploads(string $company, CarbonImmutable $since, CarbonImmutable $before): Collection
    {
        $arrived = fn (string $model): Builder => $model::query()
            ->where('company_name', $company)
            ->where('created_at', '>=', $since)->where('created_at', '<', $before);

        $new = $arrived(TallyMaster::class)->toBase()->groupBy('entity')->pluck(DB::raw('COUNT(*)'), 'entity')
            ->put('voucher', $arrived(TallyVoucher::class)->count());

        $received = TallySyncBatch::query()->toBase()
            ->where('company_name', $company)
            ->where('received_at', '>=', $since)->where('received_at', '<', $before)
            ->groupBy('entity')
            ->get(['entity', DB::raw('COUNT(*) as batches'), DB::raw('SUM(record_count) as records'), DB::raw('MAX(received_at) as last_at')])
            ->keyBy('entity');

        return TallySyncBatch::query()->where('company_name', $company)->distinct()->orderBy('entity')->pluck('entity')
            ->map(fn (string $entity): array => [
                'entity' => $entity,
                'records' => (int) ($received[$entity]->records ?? 0),
                'new' => (int) ($new[$entity] ?? 0),
                'batches' => (int) ($received[$entity]->batches ?? 0),
                'last_received_at' => isset($received[$entity]) ? CarbonImmutable::parse($received[$entity]->last_at)->toJSON() : null,
            ])
            ->sortBy(fn (array $row): array => [
                -$row['records'],
                match ($row['entity']) {
                    'voucher' => 0, 'ledger' => 1, default => 2
                },
            ])->values();
    }

    /**
     * Every day of the period up to today, also those without a voucher.
     *
     * @param  Collection<int, array<string, mixed>>  $cells
     * @return Collection<int, array<string, mixed>>
     */
    private function days(Collection $cells, CarbonImmutable $from, CarbonImmutable $to, CarbonImmutable $today): Collection
    {
        $byDay = $cells->groupBy('date');
        $last = $to->min(CarbonImmutable::parse($byDay->keys()->max() ?? $today)->max($today));
        $days = collect();

        for ($day = $from; $day <= $last; $day = $day->addDay()) {
            $rows = $byDay->get($day->toDateString(), collect());
            $days->push([
                'date' => $day->toDateString(),
                'vouchers' => $rows->sum('vouchers'),
                'amount' => round($rows->sum('amount'), 2),
                'cancelled' => $rows->sum('cancelled'),
                'removed' => $rows->sum('removed'),
                'types' => $rows->where('vouchers', '>', 0)->sortByDesc('vouchers')
                    ->map(fn (array $row): array => ['voucher_type' => $row['voucher_type'], 'vouchers' => $row['vouchers'], 'amount' => $row['amount']])
                    ->values(),
            ]);
        }

        return $days->reverse()->values();
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $cells
     * @param  Collection<int, array<string, mixed>>  $gaps
     * @return Collection<int, array<string, mixed>>
     */
    private function types(Collection $cells, Collection $gaps): Collection
    {
        return $cells->groupBy('voucher_type')->map(fn (Collection $rows, string $type): array => [
            'voucher_type' => $type,
            'vouchers' => $rows->sum('vouchers'),
            'amount' => round($rows->sum('amount'), 2),
            'cancelled' => $rows->sum('cancelled'),
            'removed' => $rows->sum('removed'),
            'days' => $rows->where('vouchers', '>', 0)->count(),
            'last_date' => $rows->max('date'),
            'missing' => $gaps->where('voucher_type', $type)->sum('count'),
        ])->sortByDesc('vouchers')->values();
    }

    /**
     * The numbers no voucher of their type has, where the vouchers right
     * before and after them reach into the period. One that was removed from
     * Tally is known, so its number is not missing.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function missingNumbers(string $company, ?string $type, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        // Plain numbers only: a number with letters does not follow in a row.
        $numbered = TallyVoucher::query()->toBase()
            ->where('company_name', $company)
            ->when($type, fn ($query, string $type) => $query->where('voucher_type', $type))
            ->whereRaw('CAST(CAST(voucher_number AS UNSIGNED) AS CHAR) = voucher_number')
            ->selectRaw('voucher_type, voucher_date, CAST(voucher_number AS UNSIGNED) as number');

        $paired = DB::query()->fromSub($numbered, 'numbered')->selectRaw(
            'voucher_type, number, voucher_date,
            LAG(number) OVER (PARTITION BY voucher_type ORDER BY number) as earlier,
            LAG(voucher_date) OVER (PARTITION BY voucher_type ORDER BY number) as earlier_date',
        );

        return DB::query()->fromSub($paired, 'paired')
            ->whereRaw('number > earlier + 1')
            ->orderByDesc('voucher_date')->orderBy('voucher_type')->orderByDesc('number')
            ->get()
            ->map(function (object $row): array {
                $dates = [substr($row->earlier_date, 0, 10), substr($row->voucher_date, 0, 10)];
                $count = (int) $row->number - (int) $row->earlier - 1;

                return [
                    'voucher_type' => $row->voucher_type,
                    'first' => (int) $row->earlier + 1,
                    'last' => (int) $row->number - 1,
                    'count' => $count,
                    'kind' => $count > self::LONGEST_GAP ? 'series' : 'gap',
                    // A later number can carry an earlier date.
                    'from' => min($dates),
                    'to' => max($dates),
                ];
            })
            ->filter(fn (array $row): bool => $row['to'] >= $from->toDateString() && $row['from'] <= $to->toDateString())
            ->values();
    }

    private function latestVoucher(string $company): ?string
    {
        $date = TallyVoucher::query()->toBase()->where('company_name', $company)->where('deleted_in_tally', false)->max('voucher_date');

        return $date === null ? null : substr($date, 0, 10);
    }

    /**
     * Everything held now, whatever the period: masters carry no date.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function masters(string $company): Collection
    {
        return TallyMaster::query()->toBase()->where('company_name', $company)
            ->groupBy('entity')->orderBy('entity')
            ->get(['entity', DB::raw('COUNT(*) as total'), DB::raw('SUM(CASE WHEN deleted_in_tally = 1 THEN 1 ELSE 0 END) as removed')])
            ->map(fn (object $row): array => ['entity' => $row->entity, 'total' => (int) $row->total, 'removed' => (int) $row->removed]);
    }
}
