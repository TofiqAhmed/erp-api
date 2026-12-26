<?php

namespace App\Modules\TallySync\Services;

use App\Modules\TallySync\Models\TallyMaster;
use App\Modules\TallySync\Models\TallyVoucher;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * What customers paid, read from Tally's receipt vouchers, and which
 * salesman brought it in.
 *
 * Only the lines of customers (ledgers under Sundry Debtors) count, so a
 * salesman's cash being deposited in the bank is not counted a second time.
 * A discount given on a receipt settles the customer's bill but is no money
 * received, so it is kept apart.
 *
 * The salesman is, in this order: the "<name> Recovery" cash ledger the money
 * went into; the "<name> RECOVERY" narration of a bank receipt; the
 * "<name> Customers" group the customer is in.
 */
class TallyRecoveryReader
{
    public const COUNTER = TallyCustomerGroups::COUNTER;

    public const OFFICE = TallyCustomerGroups::OFFICE;

    public const UNASSIGNED = 'Not assigned';

    private const BANK_GROUPS = ['Bank Accounts', 'Bank OD A/c'];

    private const CASH_GROUP = 'Cash-in-Hand';

    public function __construct(private readonly TallyCustomerGroups $groups) {}

    /**
     * @return Collection<int, array{date: string, voucher_number: string|null, mode: 'cash'|'bank', salesman: string, credited: float, discount: float, rounded_off: float, discount_ledgers: list<string>, lines: list<array{customer: string, receipt_no: string|null, amount: float, bills: list<array{name: string, amount: float}>}>}>
     */
    public function receipts(string $company, CarbonInterface $from, CarbonInterface $to): Collection
    {
        $this->groups->load($company);

        $types = TallyMaster::query()
            ->where('company_name', $company)
            ->where('entity', 'voucher_type')
            ->where('parent', 'Receipt')
            ->pluck('name')
            ->push('Receipt')
            ->unique();

        return TallyVoucher::query()
            ->where('company_name', $company)
            ->whereIn('voucher_type', $types)
            ->whereBetween('voucher_date', [$from->toDateString(), $to->toDateString()])
            ->where('is_cancelled', false)
            ->where('deleted_in_tally', false)
            ->select(['id', 'voucher_number', 'voucher_date', 'payload'])
            ->lazyById(500)
            ->map(fn (TallyVoucher $voucher): ?array => $this->receipt($voucher))
            ->filter()
            ->values()
            ->collect();
    }

    /**
     * Null for a receipt that no customer paid.
     *
     * @return array<string, mixed>|null
     */
    private function receipt(TallyVoucher $voucher): ?array
    {
        $payload = $voucher->payload ?? [];

        if (! empty($payload['is_optional'])) {
            return null;
        }

        $lines = [];
        $discount = 0.0;
        $roundedOff = 0.0;
        $discountLedgers = [];
        $moneyLedgers = [];
        $mode = 'cash';

        foreach ($payload['ledger_entries'] ?? [] as $entry) {
            $ledger = trim((string) ($entry['ledger_name'] ?? ''));
            $amount = (float) ($entry['amount_raw'] ?? 0);
            $groups = $this->groups->groupsOf($ledger);

            if ($this->groups->isCustomer($ledger)) {
                $lines[] = ['customer' => $ledger, 'receipt_no' => $this->receiptNumber($entry), 'amount' => $amount, 'bills' => $this->billsPaid($entry)];
            } elseif ($amount < 0 && array_intersect(self::BANK_GROUPS, $groups) !== []) {
                $mode = 'bank';
            } elseif ($amount < 0 && in_array(self::CASH_GROUP, $groups, true)) {
                $moneyLedgers[] = $ledger;
            } elseif ($amount < 0) {
                $discount -= $amount;
                $roundedOff -= preg_match('/^round/i', $ledger) === 1 ? $amount : 0;
                $discountLedgers[] = $ledger;
            }
        }

        if ($lines === []) {
            return null;
        }

        return [
            'date' => $voucher->voucher_date->toDateString(),
            'voucher_number' => $voucher->voucher_number,
            'mode' => $mode,
            'salesman' => $this->salesman($moneyLedgers, (string) ($payload['narration'] ?? ''), $lines[0]['customer']),
            'credited' => array_sum(array_column($lines, 'amount')),
            'discount' => $discount,
            // The part of the discount that only rounds the amount off.
            'rounded_off' => $roundedOff,
            'discount_ledgers' => array_values(array_unique($discountLedgers)),
            'lines' => $lines,
        ];
    }

    /**
     * @param  list<string>  $moneyLedgers
     */
    private function salesman(array $moneyLedgers, string $narration, string $customer): string
    {
        foreach ([...$moneyLedgers, $narration] as $text) {
            if (preg_match('/^\s*(.+?)\s+recovery\b/iu', $text, $match) === 1 && $this->groups->salesmanNamed($match[1]) !== null) {
                return $this->groups->salesmanNamed($match[1]);
            }

            if (mb_strtolower(trim($text)) === mb_strtolower(self::COUNTER)) {
                return self::COUNTER;
            }
        }

        return $this->groups->salesmanOf($customer) ?? self::UNASSIGNED;
    }

    /**
     * The bills the line is set against; what is paid on account names none.
     *
     * @param  array<string, mixed>  $entry
     * @return list<array{name: string, amount: float}>
     */
    private function billsPaid(array $entry): array
    {
        $allocations = $entry['extra']['billallocations'] ?? [];

        return collect(array_is_list($allocations) ? $allocations : [$allocations])
            ->filter(fn (array $bill): bool => ($bill['billtype'] ?? null) === 'Agst Ref' && isset($bill['name']))
            ->map(fn (array $bill): array => ['name' => (string) $bill['name'], 'amount' => (float) ($bill['amount'] ?? 0)])
            ->values()
            ->all();
    }

    /**
     * The paper receipt's number, which the accountant types at the start of
     * the line's narration ("92609 - KHADIM RECOVERY").
     *
     * @param  array<string, mixed>  $entry
     */
    private function receiptNumber(array $entry): ?string
    {
        $narration = $entry['extra']['narration'] ?? null;

        return is_string($narration) && preg_match('/^\s*(\d+)\b/', $narration, $match) === 1 ? $match[1] : null;
    }
}
