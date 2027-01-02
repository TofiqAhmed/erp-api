<?php

namespace App\Modules\TallySync\Services;

use App\Modules\TallySync\Models\TallyMaster;
use App\Modules\TallySync\Models\TallySyncBatch;
use App\Modules\TallySync\Models\TallySyncState;
use App\Modules\TallySync\Models\TallyVoucher;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class TallySyncIngestService
{
    public function __construct(
        private readonly TallyLedgerPostingWriter $postings,
        private readonly TallyStockAndSalesWriter $stockAndSales,
        private readonly TallyStockItemNames $itemNames,
        private readonly TallyLedgerNames $ledgerNames,
        private readonly TallyUserActivityWriter $userActivity,
    ) {}

    /**
     * Apply one batch of masters. A batch the agent sends twice is applied
     * once, and a record older (lower AlterID) than the one already held
     * never overwrites it.
     *
     * @param  array<int, array<string, mixed>>  $records
     * @return array{status: string, received: int, written: int, last_alter_id: int}
     */
    public function ingestMasters(string $batchUuid, string $companyName, string $entity, array $records): array
    {
        return $this->ingest(
            $batchUuid, $companyName, $entity, $records,
            TallySyncState::STREAM_MASTERS, TallyMaster::class,
            fn (array $record, string $now): array => [
                'company_name' => $companyName,
                'entity' => $entity,
                'guid' => $record['guid'],
                'alter_id' => $record['alter_id'],
                'name' => $record['name'],
                'parent' => $record['parent'] ?? null,
                'opening_balance_raw' => $record['opening_balance_raw'] ?? null,
                'opening_balance' => $record['opening_balance_raw'] ?? null,
                'payload' => json_encode($record['payload']),
                'deleted_in_tally' => false,
                'synced_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            ['company_name', 'entity', 'alter_id', 'name', 'parent', 'opening_balance_raw', 'opening_balance', 'payload', 'deleted_in_tally', 'synced_at', 'updated_at'],
        );
    }

    /**
     * @param  array<int, array<string, mixed>>  $records
     * @return array{status: string, received: int, written: int, last_alter_id: int}
     */
    public function ingestVouchers(string $batchUuid, string $companyName, array $records): array
    {
        // One sent again, or late, may still have a ledger's earlier name.
        $ledgers = $this->ledgerNames->current($companyName);

        return $this->ingest(
            $batchUuid, $companyName, 'voucher', $records,
            TallySyncState::STREAM_VOUCHERS, TallyVoucher::class,
            fn (array $record, string $now): array => [
                'company_name' => $companyName,
                'guid' => $record['guid'],
                'alter_id' => $record['alter_id'],
                'voucher_type' => $record['voucher_type'],
                'voucher_number' => $record['voucher_number'] ?? null,
                'voucher_date' => $record['voucher_date'],
                'party_ledger' => $ledgers[$record['party_ledger'] ?? ''] ?? $record['party_ledger'] ?? null,
                'amount_raw' => $record['amount_raw'] ?? null,
                'amount' => $record['amount_raw'] ?? null,
                'is_cancelled' => (bool) ($record['is_cancelled'] ?? false),
                'payload' => json_encode($record['payload']),
                'deleted_in_tally' => false,
                'synced_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            ['company_name', 'alter_id', 'voucher_type', 'voucher_number', 'voucher_date', 'party_ledger', 'amount_raw', 'amount', 'is_cancelled', 'payload', 'deleted_in_tally', 'synced_at', 'updated_at'],
            function (array $guids): void {
                $vouchers = TallyVoucher::query()->whereIn('guid', $guids)->get(TallyStockAndSalesWriter::COLUMNS);
                $this->postings->rewrite($vouchers);
                $this->stockAndSales->rewrite($vouchers);
            },
        );
    }

    /**
     * @param  array<int, array<string, mixed>>  $records
     * @param  class-string<TallyMaster|TallyVoucher>  $model
     * @param  callable(array<string, mixed>, string): array<string, mixed>  $toRow
     * @param  list<string>  $updateColumns
     * @param  (callable(list<string>): void)|null  $afterWrite  Given the GUIDs just written, inside the transaction
     * @return array{status: string, received: int, written: int, last_alter_id: int}
     */
    private function ingest(
        string $batchUuid,
        string $companyName,
        string $entity,
        array $records,
        string $stream,
        string $model,
        callable $toRow,
        array $updateColumns,
        ?callable $afterWrite = null,
    ): array {
        $duplicate = ['status' => 'duplicate', 'received' => count($records), 'written' => 0, 'last_alter_id' => $this->lastAlterId($companyName, $stream)];

        if (TallySyncBatch::query()->where('batch_uuid', $batchUuid)->exists()) {
            return $duplicate;
        }

        try {
            return DB::transaction(function () use ($batchUuid, $companyName, $entity, $records, $stream, $model, $toRow, $updateColumns, $afterWrite): array {
                TallySyncBatch::create([
                    'batch_uuid' => $batchUuid,
                    'company_name' => $companyName,
                    'entity' => $entity,
                    'record_count' => count($records),
                    'received_at' => now(),
                ]);

                $held = $model::query()
                    ->whereIn('guid', array_column($records, 'guid'))
                    ->pluck('alter_id', 'guid');

                $now = now()->toDateTimeString();
                $rows = [];

                foreach ($records as $record) {
                    $heldAlterId = $held[$record['guid']] ?? null;

                    if ($heldAlterId !== null && $heldAlterId > $record['alter_id']) {
                        continue;
                    }

                    $rows[] = $toRow($record, $now);
                }

                if ($rows !== []) {
                    $names = match ($entity) {
                        'stock_item' => $this->itemNames,
                        'ledger' => $this->ledgerNames,
                        default => null,
                    };
                    $renamed = $names?->renamed($companyName, $rows) ?? [];
                    $model::query()->upsert($rows, ['guid'], $updateColumns);
                    $names?->move($companyName, $renamed);

                    if ($afterWrite !== null) {
                        $afterWrite(array_column($rows, 'guid'));
                    }

                    $this->userActivity->write($companyName, $entity, $records, $held->all());
                }

                $state = TallySyncState::query()->firstOrCreate(
                    ['company_name' => $companyName, 'stream' => $stream],
                    ['last_alter_id' => 0],
                );
                $state->last_alter_id = max($state->last_alter_id, (int) max(array_column($records, 'alter_id')));
                $state->last_synced_at = now();
                $state->last_error = null;
                $state->save();

                return ['status' => 'applied', 'received' => count($records), 'written' => count($rows), 'last_alter_id' => $state->last_alter_id];
            });
        } catch (UniqueConstraintViolationException) {
            // Two requests for one batch raced; the other one won.
            return $duplicate;
        }
    }

    private function lastAlterId(string $companyName, string $stream): int
    {
        return (int) TallySyncState::query()
            ->where('company_name', $companyName)
            ->where('stream', $stream)
            ->value('last_alter_id');
    }
}
