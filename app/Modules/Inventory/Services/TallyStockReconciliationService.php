<?php

namespace App\Modules\Inventory\Services;

use App\Modules\Inventory\Models\StockBatch;
use App\Modules\Inventory\Models\StockLedgerEntry;
use App\Modules\Inventory\Models\StockSummaryImport;
use App\Modules\Procurement\Models\Product;
use Carbon\Carbon;

class TallyStockReconciliationService
{
    /**
     * Differences up to this size are rounding, not a mismatch.
     */
    private const TOLERANCE = 0.001;

    /**
     * Compare the file's Opening Balance with what the system held after the
     * last upload dated before the file. Using that point in time, rather than
     * today's stock, means re-uploading a file reports the same differences.
     *
     * @param  array<int, array{name: string, unit: string|null, qty: float}>  $openings  keyed by product id
     * @return array{previous_date: string|null, gap_days: int|null, checked: int, matched: int, differences: array<int, array<string, mixed>>}
     */
    public function reconcile(int $branchId, ?int $warehouseId, Carbon $asOfDate, array $openings): array
    {
        $previousDate = StockSummaryImport::query()
            ->where('branch_id', $branchId)
            ->whereDate('as_of_date', '<', $asOfDate->toDateString())
            ->max('as_of_date');

        // Nothing to compare against on a branch's first upload.
        if ($previousDate === null || $warehouseId === null) {
            return ['previous_date' => null, 'gap_days' => null, 'checked' => 0, 'matched' => 0, 'differences' => []];
        }

        $systemStock = $this->stockBefore($warehouseId, $asOfDate);
        $differences = [];
        $matched = 0;

        foreach ($openings as $productId => $opening) {
            $system = $systemStock[$productId] ?? null;
            $difference = round($opening['qty'] - ($system ?? 0), 3);

            if (abs($difference) <= self::TOLERANCE) {
                $matched++;

                continue;
            }

            $differences[] = [
                'type' => $system === null ? 'new' : 'mismatch',
                'name' => $opening['name'],
                'unit' => $opening['unit'],
                'system_qty' => round($system ?? 0, 3),
                'tally_opening' => $opening['qty'],
                'difference' => $difference,
            ];
        }

        // Stock the system still holds for products the file doesn't mention.
        $missing = array_filter(
            array_diff_key($systemStock, $openings),
            fn (float $qty) => abs($qty) > self::TOLERANCE
        );
        $products = Product::query()->whereKey(array_keys($missing))->get(['id', 'name', 'unit'])->keyBy('id');

        foreach ($missing as $productId => $qty) {
            $differences[] = [
                'type' => 'missing_from_file',
                'name' => $products->get($productId)?->name,
                'unit' => $products->get($productId)?->unit,
                'system_qty' => round($qty, 3),
                'tally_opening' => null,
                'difference' => null,
            ];
        }

        // Biggest differences first; products missing from the file last.
        usort($differences, fn (array $a, array $b) => abs($b['difference'] ?? 0) <=> abs($a['difference'] ?? 0));

        return [
            'previous_date' => Carbon::parse($previousDate)->toDateString(),
            'gap_days' => (int) Carbon::parse($previousDate)->startOfDay()->diffInDays($asOfDate),
            'checked' => count($openings) + count($missing),
            'matched' => $matched,
            'differences' => $differences,
        ];
    }

    /**
     * Each product's stock as it stood before the given date: the Tally sync
     * batch's balance from the latest earlier upload, plus any other batches
     * received before then.
     *
     * @return array<int, float> keyed by product id
     */
    private function stockBefore(int $warehouseId, Carbon $date): array
    {
        $stock = [];

        $syncBalances = StockLedgerEntry::query()
            ->join('stock_batches', 'stock_batches.id', '=', 'stock_ledger_entries.stock_batch_id')
            ->join('stock_summary_imports', 'stock_summary_imports.id', '=', 'stock_ledger_entries.reference_id')
            ->where('stock_ledger_entries.reference_type', StockSummaryImport::class)
            ->where('stock_batches.warehouse_id', $warehouseId)
            ->where('stock_batches.batch_number', TallyStockSummaryImportService::SYNC_BATCH_NUMBER)
            ->whereDate('stock_summary_imports.as_of_date', '<', $date->toDateString())
            ->orderBy('stock_summary_imports.as_of_date')
            ->orderBy('stock_ledger_entries.id')
            ->toBase()
            ->get(['stock_batches.product_id', 'stock_ledger_entries.balance_after']);

        // Later rows overwrite earlier ones, leaving the latest balance.
        foreach ($syncBalances as $entry) {
            $stock[$entry->product_id] = (float) $entry->balance_after;
        }

        $otherBatches = StockBatch::query()
            ->where('warehouse_id', $warehouseId)
            ->where('batch_number', '!=', TallyStockSummaryImportService::SYNC_BATCH_NUMBER)
            ->whereHas('stockReceipt', fn ($query) => $query->whereDate('received_date', '<', $date->toDateString()))
            ->groupBy('product_id')
            ->selectRaw('product_id, SUM(qty_remaining) as qty')
            ->toBase()
            ->get();

        foreach ($otherBatches as $row) {
            $stock[$row->product_id] = ($stock[$row->product_id] ?? 0) + (float) $row->qty;
        }

        return $stock;
    }
}
