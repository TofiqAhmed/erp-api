<?php

namespace App\Modules\TallySync\Services;

use App\Modules\TallySync\Models\TallySyncRequest;
use App\Modules\TallySync\Models\TallyVoucher;
use Brick\Math\BigDecimal;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Sets a light list of Tally's vouchers against what the ERP holds. Tally gives a voucher a new AlterID at every
 * change, so the same GUID with the same AlterID is the same voucher, down to its last field.
 *
 * It only records what differs; the vouchers themselves are put right by reading those days from Tally again.
 */
class TallyCompareService
{
    /** In Tally, not in the ERP (or wrongly marked there as removed). */
    public const MISSING = 'missing';

    /** On both sides on the same date, but changed in Tally since the ERP read it. */
    public const CHANGED = 'changed';

    /** On both sides, under another date in Tally. */
    public const MOVED = 'moved';

    /** In the ERP, but Tally no longer lists it on that date. */
    public const REMOVED = 'removed';

    public const STATUSES = [self::MISSING, self::CHANGED, self::MOVED, self::REMOVED];

    /**
     * Compare one stretch of days. Sending the same stretch again replaces its result.
     *
     * @param  list<array{guid: string, alter_id: int, date: string, voucher_type: string, voucher_number: ?string, party_ledger: ?string, amount: string}>  $listed  Every voucher Tally lists from $from to $to
     * @return array{listed: int, differences: int}
     */
    public function compare(TallySyncRequest $request, string $from, string $to, array $listed): array
    {
        return DB::transaction(function () use ($request, $from, $to, $listed): array {
            $this->days($request)->whereBetween('date', [$from, $to])->delete();
            $this->differences($request)->whereBetween('date', [$from, $to])->delete();

            $company = $request->tally_company;
            $columns = ['id', 'guid', 'alter_id', 'voucher_type', 'voucher_number', 'voucher_date', 'party_ledger', 'deleted_in_tally'];

            $tally = collect($listed)->keyBy('guid');
            $here = TallyVoucher::query()->toBase()
                ->where('company_name', $company)->where('deleted_in_tally', false)
                ->whereBetween('voucher_date', [$from, $to])
                ->get($columns)->keyBy('guid');
            // Listed by Tally on these days, but not held on them: another date, marked removed, or not there at all.
            $elsewhere = $tally->keys()->diff($here->keys())->chunk(500)->flatMap(
                fn (Collection $guids) => TallyVoucher::query()->toBase()
                    ->where('company_name', $company)->whereIn('guid', $guids->all())->get($columns),
            )->keyBy('guid');

            $rows = [];
            foreach ($tally as $guid => $voucher) {
                $held = $here[$guid] ?? $elsewhere[$guid] ?? null;
                $status = $this->statusOf($voucher, $held);
                if ($status !== null) {
                    $rows[$guid] = $this->difference($request, $status, $voucher, $status === self::MISSING ? null : $held);
                }
            }

            // Found already under another date of this comparison: moved, not removed.
            $gone = $here->diffKeys($tally);
            $moved = $gone->keys()->chunk(500)->flatMap(
                fn (Collection $guids) => $this->differences($request)->where('status', self::MOVED)->whereIn('guid', $guids->all())->pluck('guid'),
            )->flip();
            foreach ($gone->diffKeys($moved) as $guid => $held) {
                $rows[$guid] = $this->difference($request, self::REMOVED, null, $held);
            }

            $erpAmounts = $this->amountsHeld(array_values(array_unique([
                ...collect($rows)->pluck('erp_voucher_id')->filter()->all(),
                ...$gone->pluck('id')->all(),
            ])));
            foreach ($rows as $guid => $row) {
                $rows[$guid]['erp_amount'] = $erpAmounts[$row['erp_voucher_id']] ?? null;
            }

            // A voucher first taken as removed, now found under its new date.
            collect(array_keys($rows))->chunk(500)->each(
                fn (Collection $guids) => $this->differences($request)->whereIn('guid', $guids->all())->delete(),
            );
            foreach (array_chunk(array_values($rows), 500) as $chunk) {
                DB::table('tally_compare_vouchers')->insert($chunk);
            }

            $this->storeTotals($request, $tally, $here, $erpAmounts);

            return ['listed' => $tally->count(), 'differences' => count($rows)];
        });
    }

    /**
     * How many vouchers differ, by status.
     *
     * @return array<string, int>
     */
    public function summary(TallySyncRequest $request): array
    {
        $found = $this->differences($request)->groupBy('status')->pluck(DB::raw('COUNT(*)'), 'status');

        return collect(self::STATUSES)->mapWithKeys(fn (string $status): array => [$status => (int) ($found[$status] ?? 0)])->all();
    }

    /**
     * Every day to read again to put the differences right: a moved voucher's old day as well as its new one.
     *
     * @return list<string>
     */
    public function daysToFix(TallySyncRequest $request): array
    {
        $dates = fn (string $column): Collection => $this->differences($request)->whereNotNull($column)->distinct()->pluck($column);

        return $dates('tally_date')->merge($dates('erp_date'))
            ->map(fn (string $date): string => substr($date, 0, 10))
            ->unique()->sort()->values()->all();
    }

    /**
     * Each day and voucher type, with what each side held and how many vouchers differ.
     *
     * @return list<array<string, mixed>>
     */
    public function dayRows(TallySyncRequest $request): array
    {
        $differing = $this->differences($request)
            ->groupBy('date', 'voucher_type', 'status')
            ->get(['date', 'voucher_type', 'status', DB::raw('COUNT(*) as vouchers')])
            ->groupBy(fn (object $row): string => substr($row->date, 0, 10).'|'.$row->voucher_type);
        $counts = fn (string $key): array => collect(self::STATUSES)->mapWithKeys(fn (string $status): array => [
            $status => (int) ($differing[$key] ?? collect())->where('status', $status)->sum('vouchers'),
        ])->all();

        $rows = $this->days($request)->orderByDesc('date')->orderBy('voucher_type')->get()->map(fn (object $row): array => [
            'date' => substr($row->date, 0, 10),
            'voucher_type' => $row->voucher_type,
            'tally_count' => (int) $row->tally_count,
            'tally_amount' => (float) $row->tally_amount,
            'erp_count' => (int) $row->erp_count,
            'erp_amount' => (float) $row->erp_amount,
            ...$counts(substr($row->date, 0, 10).'|'.$row->voucher_type),
        ]);

        return $rows->all();
    }

    /**
     * @param  array<string, mixed>  $voucher
     */
    private function statusOf(array $voucher, ?object $held): ?string
    {
        if ($held === null || $held->deleted_in_tally) {
            return self::MISSING;
        }
        // The ERP may have read a newer version since this list was made.
        if ($held->alter_id > $voucher['alter_id']) {
            return null;
        }
        if (substr($held->voucher_date, 0, 10) !== $voucher['date']) {
            return self::MOVED;
        }

        return (int) $held->alter_id === $voucher['alter_id'] ? null : self::CHANGED;
    }

    /**
     * @param  array<string, mixed>|null  $voucher
     * @return array<string, mixed>
     */
    private function difference(TallySyncRequest $request, string $status, ?array $voucher, ?object $held): array
    {
        $erpDate = $held === null ? null : substr($held->voucher_date, 0, 10);

        return [
            'tally_sync_request_id' => $request->id,
            'status' => $status,
            'date' => $voucher['date'] ?? $erpDate,
            'guid' => $voucher['guid'] ?? $held->guid,
            'voucher_type' => $voucher['voucher_type'] ?? $held->voucher_type,
            'voucher_number' => $voucher['voucher_number'] ?? $held?->voucher_number,
            'party_ledger' => $voucher['party_ledger'] ?? $held?->party_ledger,
            'tally_date' => $voucher['date'] ?? null,
            'erp_date' => $erpDate,
            'tally_amount' => $voucher['amount'] ?? null,
            'erp_amount' => null,
            'erp_voucher_id' => $held?->id,
        ];
    }

    /**
     * The amount Tally's list would show for these vouchers as the ERP holds them: their first ledger line. (The
     * ERP's own amount is the total of the debits, which differs where a voucher has several of them.)
     *
     * @param  list<int>  $ids
     * @return array<int, string>
     */
    private function amountsHeld(array $ids): array
    {
        $amounts = [];
        foreach (array_chunk($ids, 200) as $chunk) {
            foreach (TallyVoucher::query()->findMany($chunk, ['id', 'payload']) as $voucher) {
                $amounts[$voucher->id] = ltrim((string) ($voucher->payload['ledger_entries'][0]['amount_raw'] ?? '0'), '-') ?: '0';
            }
        }

        return $amounts;
    }

    /**
     * @param  Collection<string, array<string, mixed>>  $tally
     * @param  Collection<string, object>  $here
     * @param  array<int, string>  $erpAmounts  By voucher id, for those that differ
     */
    private function storeTotals(TallySyncRequest $request, Collection $tally, Collection $here, array $erpAmounts): void
    {
        $totals = [];
        $add = function (string $side, string $date, string $type, string $amount) use (&$totals, $request): void {
            $row = &$totals[$date.'|'.$type];
            $row ??= [
                'tally_sync_request_id' => $request->id, 'date' => $date, 'voucher_type' => $type,
                'tally_count' => 0, 'tally_amount' => '0', 'erp_count' => 0, 'erp_amount' => '0',
            ];
            $row[$side.'_count']++;
            $row[$side.'_amount'] = (string) BigDecimal::of($row[$side.'_amount'])->plus($amount);
        };

        foreach ($tally as $voucher) {
            $add('tally', $voucher['date'], $voucher['voucher_type'], $voucher['amount']);
        }
        foreach ($here as $guid => $held) {
            // The same version on both sides has the same amount.
            $add('erp', substr($held->voucher_date, 0, 10), $held->voucher_type, $erpAmounts[$held->id] ?? $tally[$guid]['amount']);
        }

        foreach (array_chunk(array_values($totals), 500) as $chunk) {
            DB::table('tally_compare_days')->insert($chunk);
        }
    }

    private function days(TallySyncRequest $request): Builder
    {
        return DB::table('tally_compare_days')->where('tally_sync_request_id', $request->id);
    }

    public function differences(TallySyncRequest $request): Builder
    {
        return DB::table('tally_compare_vouchers')->where('tally_sync_request_id', $request->id);
    }
}
