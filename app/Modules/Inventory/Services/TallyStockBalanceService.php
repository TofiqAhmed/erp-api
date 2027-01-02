<?php

namespace App\Modules\Inventory\Services;

use App\Modules\TallySync\Models\TallyMaster;
use App\Modules\TallySync\Models\TallyStockLine;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Stock in hand per Tally stock item, worked out the way Tally's Stock
 * Summary is: the item's opening balance, plus everything received, less
 * everything issued, up to the date asked for. A physical count resets the
 * item to the quantity counted, at the point it was entered: what moved later
 * that day still counts.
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
            // Lines of cost alone move nothing.
            ->where('qty', '!=', 0)
            ->groupBy('stock_item')
            ->toBase()
            ->selectRaw('stock_item, sum(case when qty > 0 then qty else 0 end) as inward, sum(case when qty < 0 then -qty else 0 end) as outward, max(voucher_date) as last_moved_on')
            ->get()
            ->keyBy('stock_item');

        $counts = $this->latestCounts($lines()->where('is_physical_count', true)->get(['stock_item', 'voucher_date', 'tally_voucher_id', 'qty']));
        $movedBeforeCount = $counts->isEmpty() ? collect() : $lines()
            ->where('is_physical_count', false)
            ->where(function ($query) use ($counts): void {
                foreach ($counts as $item => $count) {
                    $query->orWhere(fn ($q) => $q->where('stock_item', $item)->where(fn ($before) => $before
                        ->where('voucher_date', '<', $count['date'])
                        ->orWhere(fn ($day) => $day->where('voucher_date', $count['date'])->where('tally_voucher_id', '<', $count['voucher']))));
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
     * What the stock in hand is worth, by each item's costing method in Tally:
     * first-in first-out (what is left is the stock received last) or average
     * cost. Stock below zero takes its average cost off the total, whatever the
     * method, as in Tally. Items with nothing in hand, or no known cost, are
     * left out.
     *
     * @param  Collection<string, array{closing: float}>  $balances  As balances() gives them for the same day
     * @return array<string, float> by stock item name
     */
    public function stockValues(string $company, string $asOf, Collection $balances): array
    {
        $values = [];

        foreach ($this->receipts($company, $asOf) as $item => $received) {
            $onHand = (float) ($balances[$item]['closing'] ?? 0);

            $value = $received['fifo'] && $onHand > 0
                ? $this->valueOfLatest($received['layers'], $onHand)
                : $onHand * ($this->averageCost($received['layers']) ?? 0.0);

            if ($value != 0) {
                $values[$item] = $value;
            }
        }

        return $values;
    }

    /**
     * Average cost per unit: the opening value and everything received, over
     * the opening quantity and every quantity received, both less what was
     * returned to suppliers.
     *
     * @return array<string, float> by stock item name
     */
    public function averageCosts(string $company, string $asOf): array
    {
        return array_filter(array_map(
            fn (array $received): ?float => $this->averageCost($received['layers']),
            $this->receipts($company, $asOf),
        ));
    }

    /**
     * What went in the period for less than the goods had cost, by at least
     * $least a unit. An item's lines on one bill count together, as a bag given
     * free with the ones paid for is a discount on them. By first-in first-out that is the cost of the
     * very stock that left, for other items the average cost up to that day.
     * Sales that Tally had no stock for go at the average too.
     *
     * @return array{below: array<int, array{qty: float, amount: float, cost: float, last_cost: float|null}>, unknown: list<int>} by the id of the item's first line on the bill; cost is of one unit, last_cost is that of the latest purchase, and unknown are the lines of items without a cost
     */
    public function soldBelowCost(string $company, string $from, string $to, float $least): array
    {
        $onHand = $this->balances($company, Carbon::parse($from)->subDay()->toDateString())->map(fn (array $balance): float => $balance['closing'])->all();
        $receipts = $this->receipts($company, $to);
        $counted = [];
        $known = [];
        $below = [];
        $unknown = [];
        $bill = null;
        $sold = [];
        $judge = function () use (&$sold, &$below, &$unknown, $least): void {
            foreach ($sold as ['id' => $id, 'value' => $value, 'qty' => $qty, 'amount' => $amount, 'last_cost' => $lastCost]) {
                if ($value === null) {
                    $unknown[] = $id;
                } elseif (($value - $amount) / $qty >= $least) {
                    $below[$id] = ['qty' => $qty, 'amount' => $amount, 'cost' => $value / $qty, 'last_cost' => $lastCost];
                }
            }

            $sold = [];
        };

        // One line at a time: a year has hundreds of thousands.
        $lines = TallyStockLine::query()
            ->where('company_name', $company)
            ->whereBetween('voucher_date', [$from, $to])
            ->orderBy('voucher_date')
            ->orderBy('tally_voucher_id')
            ->orderBy('id')
            ->toBase()
            ->select(['id', 'tally_voucher_id', 'stock_item', 'base_type', 'qty', 'amount', 'voucher_date', 'is_physical_count'])
            ->cursor();

        foreach ($lines as $line) {
            if ($line->tally_voucher_id !== $bill) {
                $judge();
                $bill = $line->tally_voucher_id;
            }

            $item = $line->stock_item;
            $date = substr((string) $line->voucher_date, 0, 10);
            $qty = (float) $line->qty;
            $before = $onHand[$item] ?? 0.0;

            if ($line->is_physical_count) {
                // Counted in several places, the day's counts add up.
                $onHand[$item] = $qty + (($counted[$item] ?? null) === $date ? $before : 0);
                $counted[$item] = $date;

                continue;
            }

            $after = $onHand[$item] = $before + $qty;

            if ($line->base_type !== 'Sales' || $qty >= 0) {
                continue;
            }

            if (($known[$item]['date'] ?? null) !== $date) {
                $known[$item] = ['date' => $date, ...$this->costsOn($receipts[$item]['layers'] ?? [], $date)];
            }

            $cost = ($receipts[$item]['fifo'] ?? false) && $after >= 0
                ? $this->costOfLeaving($known[$item]['stock'], $after, -$qty)
                : $known[$item]['average'];

            $value = $cost === null || $cost <= 0 ? null : $cost * -$qty;
            $sold[$item] ??= ['id' => $line->id, 'value' => 0.0, 'qty' => 0.0, 'amount' => 0.0, 'last_cost' => $known[$item]['last']];
            $sold[$item]['value'] = $value === null || $sold[$item]['value'] === null ? null : $sold[$item]['value'] + $value;
            $sold[$item]['qty'] -= $qty;
            $sold[$item]['amount'] += (float) $line->amount;
        }

        $judge();

        return ['below' => $below, 'unknown' => $unknown];
    }

    /**
     * An item's costs as they were on a day: the average, the latest purchase's,
     * and the stock received with what went back to suppliers taken out of it,
     * the latest first.
     *
     * @param  list<array{qty: float, value: float, date: string|null}>  $layers
     * @return array{average: float|null, last: float|null, stock: list<array{qty: float, cost: float}>}
     */
    private function costsOn(array $layers, string $date): array
    {
        $layers = array_filter($layers, fn (array $layer): bool => $layer['date'] === null || $layer['date'] <= $date);
        $stock = [];
        $last = null;

        foreach ($layers as $layer) {
            if ($layer['qty'] > 0) {
                $cost = $layer['value'] / $layer['qty'];
                $last = $layer['date'] === null ? null : $cost;
                $stock[] = ['qty' => $layer['qty'], 'cost' => $cost];

                continue;
            }

            for ($back = -$layer['qty']; $back > 0 && $stock !== [];) {
                $newest = array_key_last($stock);
                $taken = min($back, $stock[$newest]['qty']);
                $back -= $taken;
                $stock[$newest]['qty'] -= $taken;

                if ($stock[$newest]['qty'] <= 0) {
                    array_pop($stock);
                }
            }
        }

        return ['average' => $this->averageCost(array_values($layers)), 'last' => $last, 'stock' => $stock];
    }

    /**
     * The cost of a unit of what left first-in first-out, with $left units
     * staying behind: those are the ones received last. Stock beyond everything
     * received is taken at the oldest cost.
     *
     * @param  list<array{qty: float, cost: float}>  $stock
     */
    private function costOfLeaving(array $stock, float $left, float $qty): ?float
    {
        if ($stock === []) {
            return null;
        }

        $value = 0.0;
        $toGo = $qty;

        foreach (array_reverse($stock) as $layer) {
            $staying = min($left, $layer['qty']);
            $left -= $staying;
            $leaving = min($toGo, $layer['qty'] - $staying);
            $value += $leaving * $layer['cost'];
            $toGo -= $leaving;

            if ($toGo <= 0) {
                break;
            }
        }

        return ($value + max($toGo, 0) * $stock[0]['cost']) / $qty;
    }

    /**
     * Each item's opening stock, then what was bought or made, oldest first,
     * with what went back to suppliers as less than nothing. The value of a
     * purchase includes its customs, clearing and freight, and what a later
     * voucher added to the item's cost without a quantity. With only opening
     * stock to add to, such a cost stands by itself with a quantity of 0.
     *
     * @return array<string, array{fifo: bool, layers: list<array{qty: float, value: float, date: string|null}>}> by stock item name; the opening stock has no date
     */
    private function receipts(string $company, string $asOf): array
    {
        $lines = TallyStockLine::query()
            ->where('company_name', $company)
            ->where(fn ($query) => $query
                ->where(fn ($q) => $q->whereIn('base_type', ['Purchase', 'Stock Journal'])->where('qty', '>=', 0))
                ->orWhere('base_type', 'Debit Note'))
            ->where('voucher_date', '<=', $asOf)
            ->orderBy('voucher_date')
            ->orderBy('tally_voucher_id')
            ->orderBy('id')
            ->toBase()
            ->get(['stock_item', 'base_type', 'qty', 'amount', 'landed_cost', 'voucher_date'])
            ->groupBy('stock_item');

        $receipts = [];

        foreach (TallyMaster::query()->where('company_name', $company)->where('entity', 'stock_item')->get(['name', 'payload']) as $item) {
            $openingQty = $this->number($item->payload['openingbalance'] ?? null);
            $layers = $openingQty > 0
                ? [['qty' => $openingQty, 'value' => abs($this->number($item->payload['openingvalue'] ?? null)), 'date' => null]]
                : [];

            $lastPurchase = null;

            foreach ($lines->get($item->name, []) as $line) {
                $qty = (float) $line->qty;
                $value = ((float) $line->amount + (float) $line->landed_cost) * ($line->base_type === 'Debit Note' ? -1 : 1);

                if ($qty == 0 && $lastPurchase !== null) {
                    $layers[$lastPurchase]['value'] += $value;

                    continue;
                }

                $layers[] = ['qty' => $qty, 'value' => $value, 'date' => substr((string) $line->voucher_date, 0, 10)];

                if ($qty > 0) {
                    $lastPurchase = array_key_last($layers);
                }
            }

            $receipts[$item->name] = [
                'fifo' => str_starts_with((string) ($item->payload['costingmethod'] ?? ''), 'FIFO'),
                'layers' => $layers,
            ];
        }

        return $receipts;
    }

    /**
     * @param  list<array{qty: float, value: float}>  $layers
     */
    private function averageCost(array $layers): ?float
    {
        $qty = array_sum(array_column($layers, 'qty'));
        $value = array_sum(array_column($layers, 'value'));

        return $qty > 0 && $value > 0 ? $value / $qty : null;
    }

    /**
     * The value of the last $qty units received. Stock beyond everything
     * received (returned or counted in) is taken at the oldest cost. Goods
     * sent back to a supplier since are looked for further back, and leave at
     * the amount they were sent back for.
     *
     * @param  list<array{qty: float, value: float}>  $layers
     */
    private function valueOfLatest(array $layers, float $qty): float
    {
        $value = 0.0;
        $unitCost = 0.0;

        foreach (array_reverse($layers) as $layer) {
            if ($layer['qty'] <= 0) {
                $qty -= $layer['qty'];
                $value += $layer['value'];

                continue;
            }

            $unitCost = $layer['value'] / $layer['qty'];
            $taken = min($qty, $layer['qty']);
            $value += $taken * $unitCost;
            $qty -= $taken;

            if ($qty <= 0) {
                return $value;
            }
        }

        return $value + $qty * $unitCost;
    }

    /**
     * The first number in a Tally amount such as "-189275.37".
     */
    private function number(mixed $raw): float
    {
        return is_string($raw) && preg_match('/-?\d[\d,]*(?:\.\d+)?/', $raw, $matches) === 1 ? (float) str_replace(',', '', $matches[0]) : 0.0;
    }

    /**
     * Each item's last count: the day, the total counted that day and the
     * voucher it was last counted in.
     *
     * @param  Collection<int, TallyStockLine>  $countLines
     * @return Collection<string, array{date: string, qty: float, voucher: int}>
     */
    private function latestCounts(Collection $countLines): Collection
    {
        return $countLines
            ->groupBy('stock_item')
            ->map(function (Collection $lines): array {
                $date = $lines->max(fn (TallyStockLine $line): string => $line->voucher_date->toDateString());

                $counted = $lines->filter(fn (TallyStockLine $line): bool => $line->voucher_date->toDateString() === $date);

                return [
                    'date' => $date,
                    'qty' => (float) $counted->sum('qty'),
                    'voucher' => (int) $counted->max('tally_voucher_id'),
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
