<?php

namespace App\Modules\TallySync\Services;

use App\Modules\TallySync\Models\TallyLedgerPosting;
use App\Modules\TallySync\Models\TallyVoucher;
use Illuminate\Support\Collection;

/**
 * Turns each voucher's ledger lines into rows of tally_ledger_postings: the
 * voucher's own ledger entries plus the ledger allocations inside its stock
 * lines, the same postings the agent checks for balance. An optional voucher
 * does not touch the books in Tally, so it posts nothing here either.
 */
class TallyLedgerPostingWriter
{
    private const DECIMAL = '/^-?\d+(\.\d+)?$/';

    public function __construct(private readonly TallyLedgerNames $ledgerNames) {}

    /**
     * Replace the postings of these vouchers with what their payload holds now.
     *
     * @param  Collection<int, TallyVoucher>  $vouchers
     */
    public function rewrite(Collection $vouchers): void
    {
        if ($vouchers->isEmpty()) {
            return;
        }

        TallyLedgerPosting::query()->whereIn('tally_voucher_id', $vouchers->modelKeys())->delete();

        $rows = [];
        $presentNames = $vouchers->pluck('company_name')->unique()
            ->mapWithKeys(fn (string $company): array => [$company => $this->ledgerNames->current($company)]);

        foreach ($vouchers as $voucher) {
            foreach ($this->postingsOf($voucher->payload ?? []) as [$ledgerName, $amount]) {
                $rows[] = [
                    'tally_voucher_id' => $voucher->id,
                    'company_name' => $voucher->company_name,
                    'ledger_name' => $presentNames[$voucher->company_name][$ledgerName] ?? $ledgerName,
                    'amount_raw' => $amount,
                    'amount' => $amount,
                ];
            }
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            TallyLedgerPosting::query()->insert($chunk);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<array{0: string, 1: string}>
     */
    private function postingsOf(array $payload): array
    {
        if (! empty($payload['is_optional'])) {
            return [];
        }

        $lines = $payload['ledger_entries'] ?? [];

        foreach ($payload['inventory_entries'] ?? [] as $stockLine) {
            array_push($lines, ...($stockLine['accounting_allocations'] ?? []));
        }

        $postings = [];

        foreach ($lines as $line) {
            $ledgerName = trim((string) ($line['ledger_name'] ?? ''));
            $amount = trim((string) ($line['amount_raw'] ?? ''));

            if ($ledgerName !== '' && preg_match(self::DECIMAL, $amount) === 1) {
                $postings[] = [$ledgerName, $amount];
            }
        }

        return $postings;
    }
}
