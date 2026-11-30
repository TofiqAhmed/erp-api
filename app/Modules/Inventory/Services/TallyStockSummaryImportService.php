<?php

namespace App\Modules\Inventory\Services;

use App\Modules\Inventory\Models\StockBatch;
use App\Modules\Inventory\Models\StockReceipt;
use App\Modules\Inventory\Models\StockSummaryImport;
use App\Modules\Inventory\Models\Warehouse;
use App\Modules\Inventory\Services\Concerns\ValidatesTallyExportFormat;
use App\Modules\Organization\Models\Branch;
use App\Modules\Procurement\Models\Product;
use App\Modules\Procurement\Models\UnitOfMeasure;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use RuntimeException;

class TallyStockSummaryImportService
{
    use ValidatesTallyExportFormat;

    public const SYNC_BATCH_NUMBER = 'TALLY-SYNC';

    public function __construct(private readonly TallyStockReconciliationService $reconciliation) {}

    /**
     * Import a Tally "Stock Summary" export for one branch. Every item's
     * on-hand quantity — summed across all its batches in the branch's
     * (auto-created) default warehouse, including any real purchase-order
     * receipts — is reconciled against that item's Closing Balance from the
     * file. The gap is absorbed into one running "sync" batch per product
     * (real receipt batches are never touched), recorded as a dated
     * stock-ledger adjustment.
     *
     * @return array{summary: array<string, mixed>, rows: array<int, array<string, mixed>>}
     */
    public function import(string $path, int $branchId, int $userId, bool $commit): array
    {
        $branch = Branch::query()->findOrFail($branchId);
        $sheet = IOFactory::load($path)->getActiveSheet();
        $this->assertTallyExportFormat($sheet);
        $highestRow = $sheet->getHighestRow();

        $asOfDate = $this->parseAsOfDate(trim((string) $sheet->getCell('B2')->getFormattedValue()));
        $sourceLabel = trim((string) $sheet->getCell('B1')->getFormattedValue()) ?: null;

        $productsByName = Product::query()->get(['id', 'name', 'unit', 'default_uom_id'])
            ->keyBy(fn (Product $product) => $this->normalize($product->name));

        $unitsOfMeasure = UnitOfMeasure::query()->get(['id', 'code', 'name']);

        $warehouseName = $this->defaultWarehouseName($branch);

        $warehouse = $commit
            ? Warehouse::query()->firstOrCreate(
                ['branch_id' => $branch->id, 'name' => $warehouseName],
                ['company_id' => $branch->company_id, 'is_active' => true],
            )
            : Warehouse::query()->where('branch_id', $branch->id)->where('name', $warehouseName)->first();

        $rows = [];
        $openings = [];

        for ($row = 5; $row <= $highestRow; $row++) {
            $name = trim((string) $sheet->getCell("A{$row}")->getFormattedValue());

            if ($name === '' || $name === 'Grand Total') {
                continue;
            }

            // Opening Balance, for reconciling against our own stock. A blank
            // cell is how Tally writes zero.
            $named = $productsByName->get($this->normalize($name));

            if ($named !== null) {
                [$openingQty, $openingUnit] = $this->parseQtyAndUnit((string) $sheet->getCell("B{$row}")->getFormattedValue());
                $openings[$named->id] = ['name' => $named->name, 'unit' => $openingUnit ?? $named->unit, 'qty' => $openingQty ?? 0.0];
            }

            [$qty, $unitLabel] = $this->parseQtyAndUnit((string) $sheet->getCell("N{$row}")->getFormattedValue());

            if ($qty === null) {
                $rows[] = $this->invalidRow($row, $name, null, 'Could not read the Closing Balance quantity.');

                continue;
            }

            $product = $productsByName->get($this->normalize($name));

            if ($product === null) {
                $rows[] = $this->invalidRow($row, $name, $unitLabel, 'No matching product found.');

                continue;
            }

            // The product's real on-hand stock, from every batch in this
            // warehouse — not just the sync batch — so a product already
            // stocked from real purchase-order receipts still shows its
            // actual current quantity here, not 0.
            $previousQty = (float) StockBatch::query()
                ->where('product_id', $product->id)
                ->where('warehouse_id', $warehouse?->id ?? -1)
                ->sum('qty_remaining');

            // Receipts dated on or after the file's date are excluded from
            // the comparison against Tally: a file can't know about stock
            // received after it, and Tally's own PO entry for a same-day
            // receipt may not have happened yet. Comparing them would erase
            // real stock. They join the reconciliation with the first import
            // dated after the receipt.
            $pendingQty = $warehouse !== null
                ? $this->unreconciledRealQty($product->id, $warehouse->id, $asOfDate)
                : 0.0;
            $reconcileQty = round($previousQty - $pendingQty, 3);

            $warnings = [];

            if ($product->unit && $unitLabel && $this->normalize($product->unit) !== $this->normalize($unitLabel)) {
                $warnings[] = "Unit in file (\"{$unitLabel}\") differs from the product's unit (\"{$product->unit}\").";
            }

            if ($qty < 0) {
                $warnings[] = 'Closing balance is negative in Tally.';
            }

            if ($pendingQty > 0) {
                $warnings[] = "{$pendingQty} received on or after this file's date is excluded from this reconciliation.";
            }

            $rows[] = [
                'row_number' => $row,
                'name' => $name,
                'unit' => $unitLabel,
                'product_id' => $product->id,
                'previous_qty' => round($previousQty, 3),
                'pending_qty' => round($pendingQty, 3),
                'tally_qty' => $qty,
                'delta' => round($qty - $reconcileQty, 3),
                'valid' => true,
                'reason' => null,
                'warnings' => $warnings,
            ];
        }

        $matched = count(array_filter($rows, fn (array $r) => $r['valid']));

        $summary = [
            'as_of_date' => $asOfDate->toDateString(),
            'source_label' => $sourceLabel,
            'warehouse_name' => $warehouseName,
            'total_rows' => count($rows),
            'matched' => $matched,
            'unmatched' => count($rows) - $matched,
            'committed' => $commit,
        ];

        // Worked out before anything is written.
        $reconciliation = $this->reconciliation->reconcile($branch->id, $warehouse?->id, $asOfDate, $openings);

        if ($commit) {
            if ($warehouse === null) {
                throw new RuntimeException('Warehouse could not be resolved.');
            }

            DB::transaction(function () use ($rows, $branch, $warehouse, $asOfDate, $sourceLabel, $summary, $userId): void {
                $import = StockSummaryImport::query()
                    ->where('branch_id', $branch->id)
                    ->whereDate('as_of_date', $asOfDate->toDateString())
                    ->first() ?? new StockSummaryImport(['branch_id' => $branch->id, 'as_of_date' => $asOfDate->toDateString()]);

                $import->fill([
                    'warehouse_id' => $warehouse->id,
                    'source_label' => $sourceLabel,
                    'total_rows' => $summary['total_rows'],
                    'matched_rows' => $summary['matched'],
                    'unmatched_rows' => $summary['unmatched'],
                    'imported_by' => $userId,
                ])->save();

                foreach ($rows as $row) {
                    if (! $row['valid']) {
                        continue;
                    }

                    $this->applyRow($row, $warehouse, $asOfDate, $import->id, $userId);
                }
            });
        }

        return ['summary' => $summary, 'rows' => $rows, 'reconciliation' => $reconciliation];
    }

    private function applyRow(array $row, Warehouse $warehouse, Carbon $asOfDate, int $importId, int $userId): void
    {
        $batch = StockBatch::query()
            ->where('product_id', $row['product_id'])
            ->where('warehouse_id', $warehouse->id)
            ->where('batch_number', self::SYNC_BATCH_NUMBER)
            ->first();

        // Real purchase-order-received batches are never touched — the sync
        // batch only plugs the gap between their total and Tally's reported
        // Closing Balance, so the product's overall on-hand quantity (across
        // every batch) ends up matching Tally.
        $otherBatchesTotal = (float) StockBatch::query()
            ->where('product_id', $row['product_id'])
            ->where('warehouse_id', $warehouse->id)
            ->where('batch_number', '!=', self::SYNC_BATCH_NUMBER)
            ->sum('qty_remaining');

        // Receipts this file can't cover aren't part of what we reconcile against
        // Tally yet (see the comment in import()) — leave their quantity out
        // of the gap the plug is meant to cover.
        $pendingQty = $this->unreconciledRealQty($row['product_id'], $warehouse->id, $asOfDate);

        $target = round($row['tally_qty'] - ($otherBatchesTotal - $pendingQty), 3);

        if ($batch === null) {
            $receipt = StockReceipt::query()->create([
                'warehouse_id' => $warehouse->id,
                'product_id' => $row['product_id'],
                'received_date' => $asOfDate->toDateString(),
                'received_by' => $userId,
                'gross_qty' => $target,
                'uom_id' => $this->resolveUomId($row['product_id'], $row['unit']),
                'notes' => 'Auto-created from Tally stock summary sync.',
            ]);

            $batch = $receipt->batches()->create([
                'product_id' => $row['product_id'],
                'warehouse_id' => $warehouse->id,
                'batch_number' => self::SYNC_BATCH_NUMBER,
                'qty_received' => $target,
                'qty_remaining' => $target,
                'status' => $target > 0 ? 'AVAILABLE' : 'DEPLETED',
            ]);

            $batch->ledgerEntries()->create([
                'type' => 'RECEIPT',
                'qty_delta' => $target,
                'balance_after' => $target,
                'reference_type' => StockSummaryImport::class,
                'reference_id' => $importId,
                'created_by' => $userId,
            ]);

            return;
        }

        // Re-importing the same branch+date reuses the same import id, so
        // this drops that date's own prior entry for this batch first —
        // a corrected re-upload never leaves a duplicate behind.
        $batch->ledgerEntries()
            ->where('reference_type', StockSummaryImport::class)
            ->where('reference_id', $importId)
            ->delete();

        $latestAppliedDate = StockSummaryImport::query()
            ->whereIn('id', $batch->ledgerEntries()
                ->where('reference_type', StockSummaryImport::class)
                ->pluck('reference_id'))
            ->max('as_of_date');

        // Only a date at or after whatever is already the latest known for
        // this product governs its current balance — an older date applied
        // out of order (e.g. a backdated correction uploaded after a newer
        // one) is still recorded for the audit trail, but can't overwrite a
        // more recent figure.
        $isGoverning = $latestAppliedDate === null || $asOfDate->toDateString() >= $latestAppliedDate;

        $batch->ledgerEntries()->create([
            'type' => 'ADJUSTMENT',
            'qty_delta' => round($target - (float) $batch->qty_remaining, 3),
            'balance_after' => $target,
            'reference_type' => StockSummaryImport::class,
            'reference_id' => $importId,
            'created_by' => $userId,
        ]);

        if ($isGoverning) {
            $batch->update([
                'qty_remaining' => $target,
                'status' => $target > 0 ? 'AVAILABLE' : 'DEPLETED',
            ]);
        }
    }

    /**
     * Sum of real (non-sync) batch quantities received on or after this
     * import's as-of date, for this product/warehouse.
     */
    private function unreconciledRealQty(int $productId, int $warehouseId, Carbon $asOfDate): float
    {
        return (float) StockBatch::query()
            ->where('product_id', $productId)
            ->where('warehouse_id', $warehouseId)
            ->where('batch_number', '!=', self::SYNC_BATCH_NUMBER)
            ->whereHas('stockReceipt', fn ($query) => $query->whereDate('received_date', '>=', $asOfDate->toDateString()))
            ->sum('qty_remaining');
    }

    private function resolveUomId(int $productId, ?string $rowUnitLabel): ?int
    {
        $product = Product::query()->find($productId);

        if ($product?->default_uom_id) {
            return $product->default_uom_id;
        }

        $candidates = array_filter([$product?->unit, $rowUnitLabel]);

        foreach ($candidates as $candidate) {
            $match = UnitOfMeasure::query()
                ->get(['id', 'code', 'name'])
                ->first(fn (UnitOfMeasure $uom) => $this->normalize($uom->code) === $this->normalize($candidate)
                    || $this->normalize($uom->name) === $this->normalize($candidate));

            if ($match) {
                return $match->id;
            }
        }

        return null;
    }

    private function parseAsOfDate(string $headerText): Carbon
    {
        if (! preg_match('/(\d{1,2}-[A-Za-z]{3}-\d{2,4})/', $headerText, $matches)) {
            throw new RuntimeException("Could not find a date in the stock summary header (\"{$headerText}\"). Expected something like \"For 26-Nov-26\".");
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

    private function invalidRow(int $row, string $name, ?string $unit, string $reason): array
    {
        return [
            'row_number' => $row,
            'name' => $name,
            'unit' => $unit,
            'product_id' => null,
            'previous_qty' => null,
            'pending_qty' => null,
            'tally_qty' => null,
            'delta' => null,
            'valid' => false,
            'reason' => $reason,
            'warnings' => [],
        ];
    }

    private function normalize(string $value): string
    {
        return mb_strtoupper(trim(preg_replace('/\s+/', ' ', $value)));
    }

    /**
     * Tally's stock summary has no warehouse breakdown, so the synced stock
     * is attributed to one auto-created warehouse per branch, named after it.
     */
    private function defaultWarehouseName(Branch $branch): string
    {
        return "{$branch->name} Warehouse";
    }
}
