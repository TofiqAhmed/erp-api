<?php

namespace App\Modules\Inventory\Services;

use App\Modules\TallySync\Models\TallyMaster;
use App\Modules\TallySync\Models\TallyStockLine;
use Illuminate\Support\Collection;

/**
 * Stock in hand per Tally stock item, worked out the way Tally's Stock
 * Summary is: the item's opening balance, plus everything received, less
 * everything issued, up to the date asked for. A physical count resets the
 * item to the quantity counted, taken as the stock at the end of that day.
 */
class TallyStockBalanceService
{
    /**
     * @return Collection<string, array{opening: float, inward: float, outward: float, count_adjustment: float, closing: float, unit: string|null, counted_on: string|null, last_moved_on: string|null}> by stock item name
     */
    public function balances(string $companyName, string $asOf): Collection
    {
        $lines = fn () => TallyStockLine::query()
            ->where('company_name', $companyName)
            ->where('voucher_date', '<=', $asOf);

        $moves = $lines()
            ->where('is_physical_count', false)
            ->groupBy('stock_item')
            ->toBase()
            ->selectRaw('stock_item, sum(case when qty > 0 then qty else 0 end) as inward, sum(case when qty < 0 then -qty else 0 end) as outward, max(voucher_date) as last_moved_on')
            ->get()
            ->keyBy('stock_item');

        $counts = $this->latestCounts($lines()->where('is_physical_count', true)->get(['stock_item', 'voucher_date', 'qty']));
        $movedBeforeCount = $counts->isEmpty() ? collect() : $lines()
            ->where('is_physical_count', false)
            ->where(function ($query) use ($counts): void {
                foreach ($counts as $item => $count) {
                    $query->orWhere(fn ($q) => $q->where('stock_item', $item)->where('voucher_date', '<=', $count['date']));
                }
            })
            ->groupBy('stock_item')
            ->toBase()
            ->selectRaw('stock_item, sum(qty) as net')
            ->pluck('net', 'stock_item');

        return TallyMaster::query()
            ->where('company_name', $companyName)
            ->where('entity', 'stock_item')
            ->get(['name', 'payload'])
            ->mapWithKeys(function (TallyMaster $item) use ($moves, $counts, $movedBeforeCount): array {
                [$opening, $unit] = $this->quantity($item->payload['openingbalance'] ?? null);
                $move = $moves->get($item->name);
                $inward = (float) ($move->inward ?? 0);
                $outward = (float) ($move->outward ?? 0);
                $count = $counts->get($item->name);

                $closing = $count === null
                    ? $opening + $inward - $outward
                    : $count['qty'] + ($inward - $outward) - (float) ($movedBeforeCount[$item->name] ?? 0);

                return [$item->name => [
                    'opening' => round($opening, 4),
                    'inward' => round($inward, 4),
                    'outward' => round($outward, 4),
                    'count_adjustment' => round($closing - ($opening + $inward - $outward), 4),
                    'closing' => round($closing, 4),
                    'unit' => $unit,
                    'counted_on' => $count['date'] ?? null,
                    'last_moved_on' => $move->last_moved_on ?? null,
                ]];
            });
    }

    /**
     * Average cost per unit: the opening value and every purchase, over the
     * opening quantity and every quantity bought.
     *
     * @return array<string, float> by stock item name
     */
    public function averageCosts(string $company, string $asOf): array
    {
        $bought = TallyStockLine::query()
            ->where('company_name', $company)
            ->where('base_type', 'Purchase')
            ->where('qty', '>', 0)
            ->where('voucher_date', '<=', $asOf)
            ->groupBy('stock_item')
            ->toBase()
            ->selectRaw('stock_item, sum(qty) as qty, sum(amount) as amount')
            ->get()
            ->keyBy('stock_item');

        $costs = [];

        foreach (TallyMaster::query()->where('company_name', $company)->where('entity', 'stock_item')->get(['name', 'payload']) as $item) {
            $openingQty = max($this->number($item->payload['openingbalance'] ?? null), 0.0);
            $openingValue = abs($this->number($item->payload['openingvalue'] ?? null));
            $qty = $openingQty + (float) ($bought[$item->name]->qty ?? 0);
            $value = $openingValue + (float) ($bought[$item->name]->amount ?? 0);

            if ($qty > 0 && $value > 0) {
                $costs[$item->name] = $value / $qty;
            }
        }

        return $costs;
    }

    /**
     * The first number in a Tally amount such as "-189275.37".
     */
    private function number(mixed $raw): float
    {
        return is_string($raw) && preg_match('/-?\d[\d,]*(?:\.\d+)?/', $raw, $matches) === 1 ? (float) str_replace(',', '', $matches[0]) : 0.0;
    }

    /**
     * Each item's last count: the day and the total counted that day.
     *
     * @param  Collection<int, TallyStockLine>  $countLines
     * @return Collection<string, array{date: string, qty: float}>
     */
    private function latestCounts(Collection $countLines): Collection
    {
        return $countLines
            ->groupBy('stock_item')
            ->map(function (Collection $lines): array {
                $date = $lines->max(fn (TallyStockLine $line): string => $line->voucher_date->toDateString());

                return [
                    'date' => $date,
                    'qty' => (float) $lines->filter(fn (TallyStockLine $line): bool => $line->voucher_date->toDateString() === $date)->sum('qty'),
                ];
            });
    }

    /**
     * "1246.00 Bag" or "4918.30 Bag = 73772.050 Kg": the first quantity and its unit.
     *
     * @return array{0: float, 1: string|null}
     */
    private function quantity(mixed $raw): array
    {
        if (! is_string($raw) || preg_match('/^\s*(-?\d[\d,]*(?:\.\d+)?)\s*([^=]*)/', $raw, $matches) !== 1) {
            return [0.0, null];
        }

        $unit = trim($matches[2]);

        return [(float) str_replace(',', '', $matches[1]), $unit === '' ? null : $unit];
    }
}
