<?php

namespace App\Modules\Inventory\Services;

use App\Modules\Inventory\Models\Sale;
use App\Modules\Inventory\Models\SaleImport;
use App\Modules\Inventory\Models\Warehouse;
use App\Modules\Inventory\Services\Concerns\ValidatesTallyExportFormat;
use App\Modules\Organization\Models\Branch;
use App\Modules\Procurement\Models\Product;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use RuntimeException;

class TallyDailySaleImportService
{
    use ValidatesTallyExportFormat;

    /**
     * Import a Tally "Stock Summary" export for one branch, reading the
     * Outwards (sold) quantity/rate/value per item instead of the Closing
     * Balance — it's the same daily file used for the stock-summary sync,
     * just a different column group. This only records a sales ledger for
     * reporting; it never touches stock batches (the stock-summary import
     * already reconciles on-hand quantity against Tally's Closing Balance,
     * which already nets out whatever sold).
     *
     * @return array{summary: array<string, mixed>, rows: array<int, array<string, mixed>>}
     */
    public function import(string $path, int $branchId, int $userId, bool $commit): array
    {
        $branch = Branch::query()->findOrFail($branchId);
        $sheet = IOFactory::load($path)->getActiveSheet();
        $this->assertTallyExportFormat($sheet);
        $highestRow = $sheet->getHighestRow();

        $saleDate = $this->parseAsOfDate(trim((string) $sheet->getCell('B2')->getFormattedValue()));
        $sourceLabel = trim((string) $sheet->getCell('B1')->getFormattedValue()) ?: null;

        $productsByName = Product::query()->get(['id', 'name', 'unit'])
            ->keyBy(fn (Product $product) => $this->normalize($product->name));

        $warehouseName = "{$branch->name} Warehouse";
        $warehouse = Warehouse::query()->where('branch_id', $branch->id)->where('name', $warehouseName)->first();

        $rows = [];

        for ($row = 5; $row <= $highestRow; $row++) {
            $name = trim((string) $sheet->getCell("A{$row}")->getFormattedValue());

            if ($name === '' || $name === 'Grand Total') {
                continue;
            }

            $outwardRaw = trim((string) $sheet->getCell("H{$row}")->getFormattedValue());
            [$qty, $unitLabel] = $this->parseQtyAndUnit($outwardRaw);
            $rate = $this->parseDecimal((string) $sheet->getCell("I{$row}")->getFormattedValue());
            $value = $this->parseDecimal((string) $sheet->getCell("J{$row}")->getFormattedValue());
            $consumption = $this->parseDecimal((string) $sheet->getCell("K{$row}")->getFormattedValue());
            $grossProfit = $this->parseDecimal((string) $sheet->getCell("L{$row}")->getFormattedValue());
            // On a sales return (negative value) Tally prints the consumption
            // without its minus sign, although its Grand Total subtracts it.
            if ($value < 0 && $consumption > 0) {
                $consumption = -$consumption;
            }
            // Tally's "Perc %" cell already holds the percentage (6.44) with a
            // literal "%" in its format; the formatted value would come back
            // multiplied by 100, so the raw number is read instead.
            $percentCell = $sheet->getCell("M{$row}")->getValue();
            $grossProfitPercent = is_numeric($percentCell) ? (float) $percentCell : $this->parseDecimal((string) $percentCell);

            // Nothing at all for this item that day — not an error, just
            // nothing to import, so it's left out of both preview tabs.
            if ($outwardRaw === '' && $value === null && $consumption === null && $grossProfit === null) {
                continue;
            }

            if ($qty === null && $outwardRaw !== '') {
                $rows[] = $this->invalidRow($row, $name, null, 'Could not read the Outwards quantity.');

                continue;
            }

            $product = $productsByName->get($this->normalize($name));

            if ($product === null) {
                $rows[] = $this->invalidRow($row, $name, $unitLabel, 'No matching product found.');

                continue;
            }

            $warnings = [];

            // Tally sometimes reports a value/profit adjustment for an item
            // with no Outwards quantity that day (e.g. a rate correction) —
            // it still carries real money, so it's kept with qty 0 rather
            // than dropped.
            if ($qty === null) {
                $qty = 0.0;
                $warnings[] = 'No Outwards quantity for this row — only a value/profit adjustment.';
            }

            if ($product->unit && $unitLabel && $this->normalize($product->unit) !== $this->normalize($unitLabel)) {
                $warnings[] = "Unit in file (\"{$unitLabel}\") differs from the product's unit (\"{$product->unit}\").";
            }

            $rows[] = [
                'row_number' => $row,
                'name' => $name,
                'unit' => $unitLabel,
                'product_id' => $product->id,
                'qty' => round($qty, 3),
                'rate' => $rate,
                'value' => $value,
                'consumption' => $consumption,
                'gross_profit' => $grossProfit,
                'gross_profit_percent' => $grossProfitPercent,
                'valid' => true,
                'reason' => null,
                'warnings' => $warnings,
            ];
        }

        $matched = count(array_filter($rows, fn (array $r) => $r['valid']));

        $summary = [
            'sale_date' => $saleDate->toDateString(),
            'source_label' => $sourceLabel,
            'warehouse_name' => $warehouse?->name,
            'total_rows' => count($rows),
            'matched' => $matched,
            'unmatched' => count($rows) - $matched,
            'committed' => $commit,
        ];

        if ($commit) {
            DB::transaction(function () use ($rows, $branch, $warehouse, $saleDate, $sourceLabel, $summary, $userId): void {
                $import = SaleImport::query()
                    ->where('branch_id', $branch->id)
                    ->whereDate('sale_date', $saleDate->toDateString())
                    ->first() ?? new SaleImport(['branch_id' => $branch->id, 'sale_date' => $saleDate->toDateString()]);

                $import->fill([
                    'warehouse_id' => $warehouse?->id,
                    'source_label' => $sourceLabel,
                    'total_rows' => $summary['total_rows'],
                    'matched_rows' => $summary['matched'],
                    'unmatched_rows' => $summary['unmatched'],
                    'imported_by' => $userId,
                ])->save();

                // Re-importing the same branch+date replaces that day's
                // sale rows rather than piling up duplicates.
                $import->sales()->delete();

                foreach ($rows as $row) {
                    if (! $row['valid']) {
                        continue;
                    }

                    $import->sales()->create([
                        'branch_id' => $branch->id,
                        'warehouse_id' => $warehouse?->id,
                        'product_id' => $row['product_id'],
                        'sale_date' => $saleDate->toDateString(),
                        'unit' => $row['unit'],
                        'qty' => $row['qty'],
                        'rate' => $row['rate'],
                        'value' => $row['value'],
                        'consumption' => $row['consumption'],
                        'gross_profit' => $row['gross_profit'],
                        'gross_profit_percent' => $row['gross_profit_percent'],
                    ]);
                }
            });
        }

        return ['summary' => $summary, 'rows' => $rows];
    }

    private function parseAsOfDate(string $headerText): Carbon
    {
        if (! preg_match('/(\d{1,2}-[A-Za-z]{3}-\d{2,4})/', $headerText, $matches)) {
            throw new RuntimeException("Could not find a date in the file's header (\"{$headerText}\"). Expected something like \"For 26-Nov-26\".");
        }

        return Carbon::createFromFormat('d-M-y', $matches[1])->startOfDay();
    }

    /**
     * @return array{0: float|null, 1: string|null}
     */
    private function parseQtyAndUnit(string $raw): array
    {
        $raw = trim($raw);

        if ($raw === '') {
            return [null, null];
        }

        if (! preg_match('/^(-?[\d,.]+)\s*(.*)$/', $raw, $matches)) {
            return [null, null];
        }

        return [(float) str_replace(',', '', $matches[1]), trim($matches[2]) ?: null];
    }

    private function parseDecimal(string $raw): ?float
    {
        $raw = trim($raw);

        if ($raw === '' || ! preg_match('/^(-?[\d,.]+)/', $raw, $matches)) {
            return null;
        }

        return (float) str_replace(',', '', $matches[1]);
    }

    private function invalidRow(int $row, string $name, ?string $unit, string $reason): array
    {
        return [
            'row_number' => $row,
            'name' => $name,
            'unit' => $unit,
            'product_id' => null,
            'qty' => null,
            'rate' => null,
            'value' => null,
            'consumption' => null,
            'gross_profit' => null,
            'gross_profit_percent' => null,
            'valid' => false,
            'reason' => $reason,
            'warnings' => [],
        ];
    }

    private function normalize(string $value): string
    {
        return mb_strtoupper(trim(preg_replace('/\s+/', ' ', $value)));
    }
}
