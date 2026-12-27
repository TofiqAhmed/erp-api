<?php

namespace App\Modules\TallySync\Services;

use App\Modules\Procurement\Models\Supplier;
use App\Modules\TallySync\Models\TallyLedgerPosting;
use App\Modules\TallySync\Models\TallyMaster;
use App\Modules\TallySync\Models\TallyVoucher;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Suppliers' bills still open on a day, as in Tally's Bills Payable: each
 * bill, what was set against it, what is left and when it falls due.
 *
 * A bill's date is the voucher's effective date and its due date is that plus
 * the credit period, as Tally has it. An amount still to pay is positive, and
 * one paid ahead is negative. What stands on a ledger without a bill is kept
 * under a line with no reference, so the lines of a supplier always add up to
 * its ledger balance.
 */
class TallySupplierBills
{
    /**
     * How far a payment's rate may stand from the bill's before the foreign
     * amount written in its narration is taken to mean something else.
     */
    private const RATE_TOLERANCE = 0.05;

    public function __construct(
        private readonly TallyVoucherTypes $voucherTypes,
        private readonly TallyLedgerNames $ledgerNames,
    ) {}

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function open(string $company, CarbonInterface $asOf): Collection
    {
        $suppliers = Supplier::query()->whereNotNull('tally_guid')->pluck('tally_group', 'tally_guid');
        $ledgers = $suppliers->keys()->chunk(500)->flatMap(fn (Collection $guids): Collection => TallyMaster::query()
            ->where('company_name', $company)
            ->where('entity', 'ledger')
            ->whereIn('guid', $guids->all())
            ->get(['guid', 'name', 'opening_balance', 'payload']))
            ->keyBy(fn (TallyMaster $ledger): string => $this->key($ledger->name));
        $bills = $this->billsOf($company, $ledgers, $asOf);

        return $ledgers->flatMap(fn (TallyMaster $ledger, string $key): array => array_map(
            fn (array $bill): array => [
                'supplier' => $ledger->name,
                'group' => $suppliers[$ledger->guid],
                ...$this->finish($bill, $this->creditPeriodOf($ledger), $asOf),
            ],
            $bills[$key],
        ))
            ->filter(fn (array $bill): bool => abs($bill['pending']) >= 0.01)
            ->values();
    }

    /**
     * Every bill of these ledgers up to a day with the lines on it, in Tally's
     * sign. The last one of a ledger has no reference and holds what stands on
     * the ledger without a bill.
     *
     * @param  Collection<string, TallyMaster>  $ledgers  By name in capitals
     * @return array<string, list<array<string, mixed>>> by the same key
     */
    public function billsOf(string $company, Collection $ledgers, CarbonInterface $asOf): array
    {
        /** @var array<string, array<string, array<string, mixed>>> $bills by ledger, then by reference */
        $bills = [];
        $presentNames = $this->ledgerNames->current($company);

        foreach ($ledgers as $key => $ledger) {
            $bills[$key] = $this->openingBills($ledger);
        }

        foreach ($this->voucherIds($company, $ledgers)->chunk(500) as $ids) {
            $vouchers = TallyVoucher::query()
                ->whereKey($ids->all())
                ->whereNotIn('voucher_type', $this->voucherTypes->offBooks($company))
                ->where('is_cancelled', false)
                ->where('deleted_in_tally', false)
                ->where('voucher_date', '<=', $asOf->toDateString())
                ->get(['id', 'voucher_type', 'voucher_number', 'voucher_date', 'payload']);

            foreach ($vouchers as $voucher) {
                $this->addVoucher($voucher, $ledgers, $presentNames, $bills);
            }
        }

        return array_map($this->settleUnknown(...), $bills);
    }

    /**
     * @param  Collection<string, TallyMaster>  $ledgers
     * @return Collection<int, int>
     */
    private function voucherIds(string $company, Collection $ledgers): Collection
    {
        return TallyLedgerPosting::query()
            // Left to itself MySQL walks every voucher for the suppliers' few.
            ->ignoreIndex('tally_ledger_postings_tally_voucher_id_foreign')
            ->where('company_name', $company)
            ->whereIn('ledger_name', $ledgers->pluck('name')->all())
            ->distinct()
            ->orderBy('tally_voucher_id')
            ->pluck('tally_voucher_id');
    }

    /**
     * The bills a ledger opened its books with. What its opening balance holds
     * beyond them goes under the line with no reference.
     *
     * @return array<string, array<string, mixed>>
     */
    private function openingBills(TallyMaster $ledger): array
    {
        $listed = $ledger->payload['billallocations'] ?? [];
        $bills = [];
        $left = (float) $ledger->opening_balance;

        foreach ((array) ($listed['name'] ?? []) as $index => $name) {
            $amount = (float) ($listed['openingbalance'][$index] ?? 0);
            $left -= $amount;
            $this->add($bills, (string) $name, $amount, true, [
                'date' => $this->date($listed['billdate'][$index] ?? null),
                'credit' => $listed['billcreditperiod'][$index] ?? null,
                'type' => 'Opening balance',
                'number' => null,
                'narration' => null,
                'foreign' => null,
            ]);
        }

        if (abs($left) >= 0.01) {
            $this->add($bills, '', $left, true, [
                'date' => null, 'credit' => null, 'type' => 'Opening balance', 'number' => null, 'narration' => null, 'foreign' => null,
            ]);
        }

        return $bills;
    }

    /**
     * @param  Collection<string, TallyMaster>  $ledgers
     * @param  array<string, string>  $presentNames  Of ledgers renamed since, by the earlier name
     * @param  array<string, array<string, array<string, mixed>>>  $bills
     */
    private function addVoucher(TallyVoucher $voucher, Collection $ledgers, array $presentNames, array &$bills): void
    {
        $payload = $voucher->payload ?? [];

        if (! empty($payload['is_optional'])) {
            return;
        }

        $billForeign = $this->foreignTotal($payload['details']['udf:vchfcamount'] ?? null);

        foreach ($payload['ledger_entries'] ?? [] as $entry) {
            $name = trim((string) ($entry['ledger_name'] ?? ''));
            $key = $this->key($presentNames[$name] ?? $name);

            if (! $ledgers->has($key)) {
                continue;
            }

            $total = (float) ($entry['amount_raw'] ?? 0);
            $narration = $this->text($entry['extra']['narration'] ?? null) ?? $this->text($payload['narration'] ?? null);
            $foreign = $total > 0 ? $billForeign : $this->foreignPaid($narration);
            $line = [
                'date' => $this->date($payload['details']['effectivedate'] ?? null) ?? $voucher->voucher_date->toDateString(),
                'posted' => $voucher->voucher_date->toDateString(),
                'type' => $voucher->voucher_type,
                'number' => $voucher->voucher_number,
                'narration' => $narration,
            ];

            $allocations = $entry['extra']['billallocations'] ?? [];
            $allocations = array_is_list($allocations) ? $allocations : [$allocations];
            $left = $total;

            foreach ($allocations as $allocation) {
                $amount = (float) ($allocation['amount'] ?? 0);
                $left -= $amount;
                $this->add($bills[$key], (string) ($allocation['name'] ?? ''), $amount, ($allocation['billtype'] ?? null) !== 'Agst Ref', [
                    ...$line,
                    'credit' => $allocation['billcreditperiod'] ?? null,
                    'foreign' => $foreign === null || $total == 0 ? null : [$foreign[0], $foreign[1] * abs($amount / $total)],
                ]);
            }

            if (abs($left) >= 0.01) {
                $this->add($bills[$key], '', $left, true, [...$line, 'credit' => null, 'foreign' => null]);
            }
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $bills
     * @param  array<string, mixed>  $line
     */
    private function add(array &$bills, string $reference, float $amount, bool $isNew, array $line): void
    {
        $reference = trim($reference);
        $key = $this->key($reference);
        $bills[$key] ??= ['reference' => $reference === '' ? null : $reference, 'known' => false, 'lines' => []];
        $bills[$key]['known'] = $bills[$key]['known'] || $isNew;
        $bills[$key]['lines'][] = ['amount' => $amount, ...$line];
    }

    /**
     * A payment against a bill that never came with the sync settles part of
     * the opening balance no bill explains, so both go under the same line.
     *
     * @param  array<string, array<string, mixed>>  $bills
     * @return list<array<string, mixed>>
     */
    private function settleUnknown(array $bills): array
    {
        $rest = $bills[''] ?? ['reference' => null, 'known' => true, 'lines' => []];
        unset($bills['']);

        foreach ($bills as $key => $bill) {
            if (! $bill['known']) {
                array_push($rest['lines'], ...$bill['lines']);
                unset($bills[$key]);
            }
        }

        return [...array_values($bills), $rest];
    }

    /**
     * @param  array<string, mixed>  $bill
     * @return array<string, mixed>
     */
    private function finish(array $bill, mixed $ledgerCredit, CarbonInterface $asOf): array
    {
        // The opening balance comes first, then the vouchers by day.
        $lines = collect($bill['lines'])->sortBy(fn (array $line): string => $line['posted'] ?? '')->values();
        $billed = $lines->where('amount', '>', 0);
        $first = $billed->first() ?? $lines->first();
        $date = $bill['reference'] === null ? null : ($first['date'] ?? null);
        $due = $date === null ? null : $this->dueDate($date, $first['credit'] ?? $ledgerCredit);
        $pending = round($lines->sum('amount'), 2);

        return [
            'reference' => $bill['reference'],
            'date' => $date,
            'due_date' => $due,
            'days_overdue' => $due === null ? null : (int) CarbonImmutable::parse($due)->diffInDays($asOf->toDateString(), false),
            'amount' => round($billed->sum('amount'), 2),
            'paid' => round(-$lines->where('amount', '<', 0)->sum('amount'), 2),
            'pending' => $pending,
            ...$this->foreignPending($lines, $pending),
            'lines' => $lines->map(fn (array $line): array => [
                'date' => $line['posted'] ?? $line['date'],
                'type' => $line['type'],
                'number' => $line['number'],
                'narration' => $line['narration'],
                'amount' => round($line['amount'], 2),
            ])->values()->all(),
        ];
    }

    /**
     * What is left of a bill in the currency it was made out in. A payment
     * counts for the foreign amount in its narration when that fits the
     * bill's rate, and otherwise for its riyals at the bill's own rate.
     *
     * @param  Collection<int, array<string, mixed>>  $lines
     * @return array{currency: string|null, foreign_amount: float|null, foreign_pending: float|null}
     */
    private function foreignPending(Collection $lines, float $pending): array
    {
        $billed = $lines->filter(fn (array $line): bool => $line['amount'] > 0 && $line['foreign'] !== null);
        $currency = $billed->first()['foreign'][0] ?? null;
        $billed = $billed->filter(fn (array $line): bool => $line['foreign'][0] === $currency);
        $foreign = $billed->sum(fn (array $line): float => $line['foreign'][1]);

        if ($currency === null || $foreign <= 0 || $pending <= 0) {
            return ['currency' => null, 'foreign_amount' => null, 'foreign_pending' => null];
        }

        $rate = $billed->sum('amount') / $foreign;
        $left = $lines->sum(function (array $line) use ($currency, $rate): float {
            $written = $line['foreign'] !== null && $line['foreign'][0] === $currency && $line['foreign'][1] > 0 ? $line['foreign'][1] : null;
            $fits = $written !== null && ($line['amount'] > 0 || abs(abs($line['amount']) / $written / $rate - 1) <= self::RATE_TOLERANCE);

            return $fits ? ($line['amount'] > 0 ? $written : -$written) : $line['amount'] / $rate;
        });

        return ['currency' => $currency, 'foreign_amount' => round($foreign, 2), 'foreign_pending' => $left >= 0.01 ? round($left, 2) : null];
    }

    /**
     * The invoice's total as Tally writes it: "$97650.000 @ ⃁ 1/$ = ⃁ 97650.00",
     * with U+20C3 as the dirham sign.
     *
     * @return array{0: string, 1: float}|null
     */
    private function foreignTotal(mixed $text): ?array
    {
        if (! preg_match('/^\s*(\$|\x{20C3}|AED|USD)\s*([\d,]+(?:\.\d+)?)/ui', (string) $this->text($text), $matches)) {
            return null;
        }

        return [$this->currency($matches[1]), (float) str_replace(',', '', $matches[2])];
    }

    /**
     * The foreign amount in a payment's narration, as in "USD 49000 PAYMENT".
     *
     * @return array{0: string, 1: float}|null
     */
    private function foreignPaid(?string $narration): ?array
    {
        if (! preg_match('/(\bUSD|\bAED|\$)\s*([\d,]+(?:\.\d+)?)/i', (string) $narration, $matches)) {
            return null;
        }

        return [$this->currency($matches[1]), (float) str_replace(',', '', $matches[2])];
    }

    private function currency(string $sign): string
    {
        return in_array(strtoupper($sign), ['$', 'USD'], true) ? 'USD' : 'AED';
    }

    /**
     * Tally gives a credit period as "60 Days" or as the due date itself
     * ("31-Dec-26"); a bill without one is due on its own date.
     */
    private function dueDate(string $date, mixed $credit): string
    {
        $credit = (string) $this->text($credit);

        if (preg_match('/^(\d+)\s*(day|week|month|year)s?$/i', $credit, $matches)) {
            $day = CarbonImmutable::parse($date);

            return (match (strtolower($matches[2])) {
                'week' => $day->addWeeks((int) $matches[1]),
                'month' => $day->addMonthsNoOverflow((int) $matches[1]),
                'year' => $day->addYearsNoOverflow((int) $matches[1]),
                default => $day->addDays((int) $matches[1]),
            })->toDateString();
        }

        return $this->date($credit) ?? $date;
    }

    private function creditPeriodOf(TallyMaster $ledger): mixed
    {
        return $ledger->payload['billcreditperiod'] ?? null;
    }

    private function date(mixed $value): ?string
    {
        $value = $this->text($value);

        if ($value === null || ! preg_match('/^(\d{8}|\d{1,2}-[a-z]{3}-\d{2,4})$/i', $value)) {
            return null;
        }

        try {
            return CarbonImmutable::parse($value)->toDateString();
        } catch (Throwable) {
            return null;
        }
    }

    private function text(mixed $value): ?string
    {
        $value = is_array($value) ? ($value[0] ?? null) : $value;

        return is_scalar($value) && trim((string) $value) !== '' ? trim((string) $value) : null;
    }

    private function key(string $name): string
    {
        return mb_strtoupper(trim($name));
    }
}
