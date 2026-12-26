<?php

namespace App\Modules\TallySync\Services;

use App\Modules\TallySync\Models\TallySale;
use Illuminate\Support\Collection;

/**
 * The VAT inside the money customers paid. Tally writes no VAT on a receipt,
 * only the bills it pays, so each part paid carries the VAT of its own bill.
 */
class TallyReceiptVat
{
    /**
     * Adds `vat`, the VAT of the bills in what the receipt credits, and
     * `unbilled`, the part of it that names no bill with a VAT line in the ERP.
     *
     * @param  Collection<int, array<string, mixed>>  $receipts  From TallyRecoveryReader
     * @return Collection<int, array<string, mixed>>
     */
    public function add(string $company, Collection $receipts): Collection
    {
        $shares = $this->shares($company, $receipts
            ->flatMap(fn (array $receipt): array => array_merge(...array_column($receipt['lines'], 'bills')))
            ->pluck('name')
            ->unique()
            ->values());

        return $receipts->map(function (array $receipt) use ($shares): array {
            $vat = 0.0;
            $billed = 0.0;

            foreach ($receipt['lines'] as $line) {
                foreach ($line['bills'] as $bill) {
                    $share = $shares[$this->key($line['customer'], $bill['name'])] ?? null;

                    if ($share !== null) {
                        $vat += $bill['amount'] * $share;
                        $billed += $bill['amount'];
                    }
                }
            }

            return [...$receipt, 'vat' => $vat, 'unbilled' => $receipt['credited'] - $billed];
        });
    }

    /**
     * How much of each bill's amount is VAT. A bill goes by its voucher number.
     *
     * @param  Collection<int, string>  $numbers
     * @return array<string, float>
     */
    private function shares(string $company, Collection $numbers): array
    {
        return $numbers->chunk(500)
            ->flatMap(fn (Collection $some): Collection => TallySale::query()
                ->join('tally_vouchers', 'tally_vouchers.id', '=', 'tally_sales.tally_voucher_id')
                ->where('tally_vouchers.company_name', $company)
                ->whereIn('tally_vouchers.voucher_number', $some->all())
                ->where('tally_vouchers.is_cancelled', false)
                ->where('tally_vouchers.deleted_in_tally', false)
                ->where('tally_sales.kind', TallySale::KIND_SALE)
                ->whereNotNull('tally_sales.vat')
                ->where('tally_sales.amount', '>', 0)
                ->toBase()
                ->get(['tally_sales.party_ledger', 'tally_vouchers.voucher_number', 'tally_sales.amount', 'tally_sales.vat']))
            ->mapWithKeys(fn (object $bill): array => [
                $this->key((string) $bill->party_ledger, (string) $bill->voucher_number) => (float) $bill->vat / (float) $bill->amount,
            ])
            ->all();
    }

    private function key(string $customer, string $number): string
    {
        return mb_strtoupper(trim($customer).'|'.trim($number));
    }
}
