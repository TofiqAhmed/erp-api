<?php

namespace App\Modules\TallySync\Services;

use App\Modules\TallySync\Models\TallyMaster;
use App\Modules\TallySync\Models\TallyVoucher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Tally never says what was deleted, so the agent sends the full list of
 * GUIDs it can still see (for one voucher date, or one kind of master) and
 * whatever is missing from it is flagged — never deleted — here.
 */
class TallySyncPresenceService
{
    public function __construct(private readonly TallyStockAndSalesWriter $stockAndSales) {}

    /**
     * @param  list<string>  $guids
     * @return array{marked_deleted: int, restored: int, existing: int}|null null when the list is empty but rows exist
     */
    public function markVouchers(string $companyName, string $date, array $guids, bool $confirmedEmpty = false): ?array
    {
        // A voucher found deleted, or back again, changes stock and sales at once.
        return $this->mark(
            TallyVoucher::query()->where('company_name', $companyName)->whereDate('voucher_date', $date),
            $guids,
            fn (array $changed) => $this->stockAndSales->rewrite(
                TallyVoucher::query()->whereIn('guid', $changed)->get(TallyStockAndSalesWriter::COLUMNS),
            ),
            $confirmedEmpty,
        );
    }

    /**
     * @param  list<string>  $guids
     * @return array{marked_deleted: int, restored: int, existing: int}|null null when the list is empty but rows exist
     */
    public function markMasters(string $companyName, string $entity, array $guids): ?array
    {
        return $this->mark(
            TallyMaster::query()->where('company_name', $companyName)->where('entity', $entity),
            $guids,
        );
    }

    /**
     * @param  Builder<TallyVoucher>|Builder<TallyMaster>  $scope
     * @param  list<string>  $guids
     * @param  (callable(list<string>): void)|null  $afterChange  Given the GUIDs flagged or restored
     * @return array{marked_deleted: int, restored: int, existing: int}|null
     */
    private function mark(Builder $scope, array $guids, ?callable $afterChange = null, bool $confirmedEmpty = false): ?array
    {
        $held = (clone $scope)->pluck('deleted_in_tally', 'guid');

        // An empty list for a day that has rows is far more likely a failed read
        // than a day where everything was deleted, so it is refused.
        if ($guids === [] && ! $confirmedEmpty && $held->isNotEmpty()) {
            return null;
        }

        $present = array_flip($guids);
        $toDelete = $held->filter(fn ($deleted, $guid) => ! $deleted && ! isset($present[$guid]))->keys()->all();
        $toRestore = $held->filter(fn ($deleted, $guid) => $deleted && isset($present[$guid]))->keys()->all();

        foreach (array_chunk($toDelete, 500) as $chunk) {
            (clone $scope)->whereIn('guid', $chunk)->update(['deleted_in_tally' => true]);
        }
        foreach (array_chunk($toRestore, 500) as $chunk) {
            (clone $scope)->whereIn('guid', $chunk)->update(['deleted_in_tally' => false]);
        }

        if ($afterChange !== null) {
            Collection::make([...$toDelete, ...$toRestore])->chunk(500)->each(fn (Collection $chunk) => $afterChange($chunk->values()->all()));
        }

        return ['marked_deleted' => count($toDelete), 'restored' => count($toRestore), 'existing' => $held->count()];
    }
}
