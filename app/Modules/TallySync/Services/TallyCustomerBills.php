<?php

namespace App\Modules\TallySync\Services;

use App\Modules\TallySync\Models\TallyMaster;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Customers' bills still open on a day and how many days old each is, counted
 * from the bill's own date. An amount the customer owes is positive.
 *
 * What a customer paid without naming a bill first settles what stands without
 * a bill, then, like what was paid ahead, the oldest bills. So the open bills
 * add up to what the customer owes.
 */
class TallyCustomerBills
{
    public function __construct(private readonly TallySupplierBills $bills) {}

    /**
     * `undated` marks what was brought into the books without the date of its
     * bill: its days are the fewest it can be.
     *
     * @param  list<string>  $customers
     * @return Collection<string, list<array{reference: string|null, date: string|null, days: int, undated: bool, amount: float, pending: float}>> by customer, oldest bill first
     */
    public function open(string $company, array $customers, CarbonInterface $asOf): Collection
    {
        $ledgers = collect($customers)->chunk(500)->flatMap(fn (Collection $names): Collection => TallyMaster::query()
            ->where('company_name', $company)
            ->where('entity', 'ledger')
            ->whereIn('name', $names->all())
            ->get(['name', 'opening_balance', 'payload']))
            ->keyBy(fn (TallyMaster $ledger): string => mb_strtoupper(trim($ledger->name)));

        $bills = $this->bills->billsOf($company, $ledgers, $asOf);

        return $ledgers->mapWithKeys(fn (TallyMaster $ledger, string $key): array => [
            $ledger->name => $this->openOf($bills[$key], $this->booksBegan($ledger), $asOf),
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $bills
     * @return list<array{reference: string|null, date: string|null, days: int, undated: bool, amount: float, pending: float}>
     */
    private function openOf(array $bills, ?string $booksBegan, CarbonInterface $asOf): array
    {
        $owed = [];
        $credit = 0.0;

        foreach ($bills as $bill) {
            // Tally writes what a customer owes as a negative amount.
            $lines = collect($bill['lines'])->map(fn (array $line): array => [...$line, 'amount' => -$line['amount']]);

            if ($bill['reference'] === null) {
                $unnamed = $lines->where('amount', '>', 0)
                    ->map(fn (array $line): array => $this->bill(null, $line['posted'] ?? $line['date'], $line['amount'], $line['amount'], $booksBegan))
                    ->all();
                [$left, $over] = $this->settle($unnamed, -$lines->where('amount', '<', 0)->sum('amount'));
                array_push($owed, ...$left);
                $credit += $over;

                continue;
            }

            $pending = $lines->sum('amount');
            $billed = $lines->where('amount', '>', 0);

            if ($pending < 0) {
                $credit -= $pending;
            } else {
                $owed[] = $this->bill($bill['reference'], $billed->first()['date'] ?? null, $billed->sum('amount'), $pending, $booksBegan);
            }
        }

        return array_map(function (array $bill) use ($asOf): array {
            $since = $bill['since'];
            unset($bill['since']);

            return [...$bill, 'days' => $since === '' ? 0 : (int) CarbonImmutable::parse($since)->diffInDays($asOf->toDateString())];
        }, $this->settle($owed, $credit)[0]);
    }

    /**
     * Takes an amount off the bills, the oldest first.
     *
     * @param  array<int, array<string, mixed>>  $bills
     * @return array{0: list<array<string, mixed>>, 1: float} the bills still open, and what is left of the amount
     */
    private function settle(array $bills, float $credit): array
    {
        usort($bills, fn (array $a, array $b): int => [$a['since'], $a['reference']] <=> [$b['since'], $b['reference']]);
        $open = [];

        foreach ($bills as $bill) {
            $settled = min($credit, $bill['pending']);
            $credit -= $settled;
            $bill['pending'] = round($bill['pending'] - $settled, 2);

            if ($bill['pending'] >= 0.01) {
                $open[] = $bill;
            }
        }

        return [$open, $credit];
    }

    /**
     * @return array{reference: string|null, date: string|null, since: string, undated: bool, amount: float, pending: float}
     */
    private function bill(?string $reference, ?string $date, float $amount, float $pending, ?string $booksBegan): array
    {
        return [
            'reference' => $reference,
            'date' => $date,
            'since' => $date ?? $booksBegan ?? '',
            'undated' => $date === null,
            'amount' => round($amount, 2),
            'pending' => $pending,
        ];
    }

    /**
     * The last day before the ledger's books in Tally: what it opened with is
     * at least that old.
     */
    private function booksBegan(TallyMaster $ledger): ?string
    {
        $from = $ledger->payload['startingfrom'] ?? null;

        return is_string($from) && preg_match('/^\d{8}$/', $from) === 1
            ? CarbonImmutable::parse($from)->subDay()->toDateString()
            : null;
    }
}
