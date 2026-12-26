<?php

namespace App\Modules\TallySync\Services;

use App\Modules\TallySync\Models\TallyMaster;
use App\Modules\TallySync\Models\TallySale;
use App\Modules\TallySync\Models\TallyStockLine;
use App\Modules\TallySync\Models\TallyVoucher;
use Illuminate\Support\Collection;

/**
 * Keeps two narrow tables in step with the vouchers, so stock and sales can
 * be summed without opening each voucher's JSON:
 *
 * - tally_stock_lines: the item lines of invoices, returns and purchases,
 *   both sides of a stock journal and the quantities of a physical count. A
 *   purchase line with an amount but no quantity, which only adds to an
 *   item's cost, is kept with a quantity of 0;
 * - tally_sales: one row per sales invoice and sales return.
 *
 * Only a voucher that stands in Tally's books writes anything: a cancelled,
 * deleted or optional one does not, and nor do orders and memoranda, which
 * move no stock. Rewriting a voucher first removes what it wrote before.
 */
class TallyStockAndSalesWriter
{
    /**
     * Tally base types whose vouchers do not move stock.
     */
    public const NON_STOCK_TYPES = [
        'Purchase Order', 'Sales Order', 'Job Work In Order', 'Job Work Out Order', 'Memorandum', 'Attendance', 'Payroll',
    ];

    public const PHYSICAL_STOCK = 'Physical Stock';

    /**
     * Base types whose lines may change an item's cost without moving stock.
     */
    private const COST_ONLY_TYPES = ['Purchase', 'Debit Note'];

    /**
     * The voucher columns rewrite() reads.
     */
    public const COLUMNS = [
        'id', 'company_name', 'voucher_type', 'voucher_number', 'voucher_date', 'party_ledger', 'amount',
        'is_cancelled', 'deleted_in_tally', 'payload',
    ];

    private const NUMBER = '/-?\d[\d,]*(?:\.\d+)?/';

    /**
     * @var array<string, array<string, string>> base type by voucher type, per company
     */
    private array $baseTypes = [];

    public function __construct(private readonly TallyStockItemNames $itemNames) {}

    /**
     * Replace what these vouchers wrote with what they hold now.
     *
     * @param  Collection<int, TallyVoucher>  $vouchers  With the COLUMNS
     */
    public function rewrite(Collection $vouchers): void
    {
        if ($vouchers->isEmpty()) {
            return;
        }

        TallyStockLine::query()->whereIn('tally_voucher_id', $vouchers->modelKeys())->delete();
        TallySale::query()->whereIn('tally_voucher_id', $vouchers->modelKeys())->delete();

        $lines = [];
        $sales = [];
        $presentNames = $vouchers->pluck('company_name')->unique()
            ->mapWithKeys(fn (string $company): array => [$company => $this->itemNames->current($company)]);

        foreach ($vouchers as $voucher) {
            $payload = $voucher->payload ?? [];

            if ($voucher->is_cancelled || $voucher->deleted_in_tally || ! empty($payload['is_optional'])) {
                continue;
            }

            $baseType = $this->baseType($voucher->company_name, $voucher->voucher_type);
            $kind = array_search($baseType, TallySale::BASE_TYPES, true);
            $stockLines = in_array($baseType, self::NON_STOCK_TYPES, true) ? [] : $this->linesOf($payload, $baseType);

            $landedCosts = $baseType === 'Purchase' ? $this->landedCosts($payload, $stockLines) : [];

            foreach ($stockLines as $index => $line) {
                $lines[] = [
                    'tally_voucher_id' => $voucher->id,
                    'company_name' => $voucher->company_name,
                    'voucher_date' => $voucher->voucher_date->toDateString(),
                    'voucher_type' => $voucher->voucher_type,
                    'base_type' => $baseType,
                    'is_physical_count' => $baseType === self::PHYSICAL_STOCK,
                    ...$line,
                    'stock_item' => $presentNames[$voucher->company_name][$line['stock_item']] ?? $line['stock_item'],
                    'landed_cost' => $landedCosts[$index] ?? null,
                ];
            }

            if ($kind !== false) {
                $party = $payload['details']['partyname'] ?? null;
                $sales[] = [
                    'tally_voucher_id' => $voucher->id,
                    'company_name' => $voucher->company_name,
                    'voucher_date' => $voucher->voucher_date->toDateString(),
                    'voucher_type' => $voucher->voucher_type,
                    'kind' => $kind,
                    'voucher_number' => $voucher->voucher_number,
                    'party' => is_string($party) && trim($party) !== '' ? mb_substr(trim($party), 0, 255) : $voucher->party_ledger,
                    'party_ledger' => $voucher->party_ledger,
                    'amount' => abs((float) $voucher->amount),
                    'vat' => $this->ledgerAmount($payload, 'VAT'),
                    'items' => count($stockLines),
                ];
            }
        }

        foreach (array_chunk($lines, 500) as $chunk) {
            TallyStockLine::query()->insert($chunk);
        }

        foreach (array_chunk($sales, 500) as $chunk) {
            TallySale::query()->insert($chunk);
        }
    }

    /**
     * What the voucher posts to one ledger, without its sign.
     *
     * @param  array<string, mixed>  $payload
     */
    public function ledgerAmount(array $payload, string $ledgerName): ?float
    {
        foreach ($payload['ledger_entries'] ?? [] as $entry) {
            if (strcasecmp(trim((string) ($entry['ledger_name'] ?? '')), $ledgerName) === 0 && is_numeric($entry['amount_raw'] ?? null)) {
                return abs((float) $entry['amount_raw']);
            }
        }

        return null;
    }

    /**
     * Expenses such as customs and freight that the voucher adds to the cost
     * of its items ("Appropriate by Value" or "by Quantity"), shared out over
     * the lines the way Tally does.
     *
     * @param  array<string, mixed>  $payload
     * @param  list<array{qty: string, amount: string|null}>  $lines
     * @return array<int, float> by line index
     */
    private function landedCosts(array $payload, array $lines): array
    {
        $costs = [];

        foreach (['amount' => 'Appropriate by Value', 'qty' => 'Appropriate by Quantity'] as $column => $method) {
            $expense = 0.0;

            foreach ($payload['ledger_entries'] ?? [] as $entry) {
                if (($entry['extra']['addlalloctype'] ?? null) === $method && is_numeric($entry['amount_raw'] ?? null)) {
                    // Tally writes a debit, which adds to the cost, as a negative amount.
                    $expense -= (float) $entry['amount_raw'];
                }
            }

            $total = array_sum(array_map(fn (array $line): float => abs((float) $line[$column]), $lines));

            if ($expense == 0.0 || $total <= 0) {
                continue;
            }

            foreach ($lines as $index => $line) {
                $costs[$index] = ($costs[$index] ?? 0.0) + round($expense * abs((float) $line[$column]) / $total, 4);
            }
        }

        return $costs;
    }

    /**
     * The Tally type a voucher type is made from, as its master records it.
     */
    public function baseType(string $companyName, string $voucherType): string
    {
        $this->baseTypes[$companyName] ??= TallyMaster::query()
            ->where('company_name', $companyName)
            ->where('entity', 'voucher_type')
            ->pluck('parent', 'name')
            ->filter()
            ->all();

        return $this->baseTypes[$companyName][$voucherType] ?? $voucherType;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<array{stock_item: string, godown: string|null, qty: string, unit: string|null, rate: string|null, amount: string|null}>
     */
    private function linesOf(array $payload, string $baseType): array
    {
        $isPhysicalCount = $baseType === self::PHYSICAL_STOCK;
        $entries = [];

        foreach ($payload['inventory_entries'] ?? [] as $entry) {
            $entries[] = [
                'item' => $entry['stock_item'] ?? null,
                'qty' => $entry['actual_qty_raw'] ?? $entry['billed_qty_raw'] ?? null,
                'rate' => $entry['rate_raw'] ?? null,
                'amount' => $entry['amount_raw'] ?? null,
                'inward' => (bool) ($entry['is_deemed_positive'] ?? false),
                'godown' => $entry['batches'][0]['godown'] ?? null,
            ];
        }

        // A stock journal's two sides come in the voucher's details.
        foreach (['inventoryentriesin', 'inventoryentriesout'] as $side) {
            foreach ($this->list($payload['details'][$side] ?? []) as $entry) {
                $batches = $this->list($entry['batchallocations'] ?? []);
                $entries[] = [
                    'item' => $entry['stockitemname'] ?? null,
                    'qty' => $entry['actualqty'] ?? $entry['billedqty'] ?? null,
                    'rate' => $entry['rate'] ?? null,
                    'amount' => $entry['amount'] ?? null,
                    'inward' => ($entry['isdeemedpositive'] ?? 'No') === 'Yes',
                    'godown' => $batches[0]['godownname'] ?? null,
                ];
            }
        }

        $lines = [];

        foreach ($entries as $entry) {
            $item = trim((string) $entry['item']);
            [$qty, $unit] = $this->quantity($entry['qty']);
            $amount = $this->number($entry['amount']);

            if ($qty === null && (float) $amount !== 0.0 && in_array($baseType, self::COST_ONLY_TYPES, true)) {
                $qty = '0';
            }

            if ($item === '' || $qty === null) {
                continue;
            }

            $lines[] = [
                'stock_item' => $item,
                'godown' => is_string($entry['godown']) && trim($entry['godown']) !== '' ? trim($entry['godown']) : null,
                'qty' => $isPhysicalCount ? $qty : $this->signed($qty, $entry['inward']),
                'unit' => $unit,
                'rate' => $this->number($entry['rate']),
                'amount' => $amount === null ? null : ltrim($amount, '-'),
            ];
        }

        return $lines;
    }

    /**
     * "5.00 Bag" or "37.00 Bag = 555.000 Kg": the first quantity and its unit.
     *
     * @return array{0: string|null, 1: string|null}
     */
    private function quantity(mixed $raw): array
    {
        if (! is_string($raw) || preg_match('/^\s*(-?\d[\d,]*(?:\.\d+)?)\s*([^=]*)/', $raw, $matches) !== 1) {
            return [null, null];
        }

        $unit = trim($matches[2]);

        return [str_replace(',', '', $matches[1]), $unit === '' ? null : $unit];
    }

    private function signed(string $qty, bool $inward): string
    {
        $magnitude = ltrim($qty, '-');

        return $inward ? $magnitude : '-'.$magnitude;
    }

    private function number(mixed $raw): ?string
    {
        return is_string($raw) && preg_match(self::NUMBER, $raw, $matches) === 1 ? str_replace(',', '', $matches[0]) : null;
    }

    /**
     * Tally sends a single child as an object and several as a list.
     *
     * @return list<array<string, mixed>>
     */
    private function list(mixed $value): array
    {
        if (! is_array($value) || $value === []) {
            return [];
        }

        return array_is_list($value) ? array_values(array_filter($value, 'is_array')) : [$value];
    }
}
