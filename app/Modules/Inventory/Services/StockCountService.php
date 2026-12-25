<?php

namespace App\Modules\Inventory\Services;

use App\Models\User;
use App\Modules\Inventory\Models\StockCount;
use App\Modules\Inventory\Models\StockCountEntry;
use App\Modules\Inventory\Models\StockCountItem;
use App\Modules\Procurement\Models\Product;
use App\Modules\Procurement\Models\ProductCategory;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Runs a stock count: which items it covers, what counters found set against
 * the Tally stock at the end of the count date, counting items again in a
 * further round, and closing the count with its result kept.
 *
 * What an item counts at is the total of its entries in the last round it was
 * counted in, so a recount replaces the first count instead of adding to it.
 * Loose pieces count as their part of a full unit, by the pieces Tally says
 * a full one holds or, where it does not say, a manager confirmed. For a sack
 * known to Tally by its weight, they are its kilos.
 */
class StockCountService
{
    /**
     * Below this, a difference is rounding, not a difference.
     */
    private const TOLERANCE = 0.0005;

    /**
     * @var Collection<int, ProductCategory>|null
     */
    private ?Collection $categories = null;

    public function __construct(
        private readonly TallyStockBalanceService $balances,
        private readonly TallyProductLookup $products,
        private readonly PackSizeService $packs,
    ) {}

    /**
     * The next reference: SC-2026-001, SC-2026-002, ...
     */
    public function nextReference(): string
    {
        $prefix = 'SC-'.today()->format('Y').'-';
        $last = StockCount::query()->where('reference', 'like', $prefix.'%')->orderByDesc('reference')->value('reference');

        return $prefix.str_pad((string) ((int) substr((string) $last, strlen($prefix)) + 1), 3, '0', STR_PAD_LEFT);
    }

    /**
     * The products the count covers, by stock item name: every product built
     * from a Tally item, in the count's group if it has one.
     *
     * @return Collection<string, Product>
     */
    public function products(StockCount $count): Collection
    {
        $products = $this->products->byItemName($count->company_name);

        if ($count->category_id === null) {
            return $products;
        }

        $ids = array_flip(ProductCategory::subtreeIds([$count->category_id]));

        return $products->filter(fn (Product $product): bool => isset($ids[$product->category_id]));
    }

    /**
     * The stock items open for counting in the count's current round: all of
     * them in the first round, then only those asked to be counted again.
     *
     * @return Collection<string, Product>
     */
    public function countable(StockCount $count): Collection
    {
        $products = $this->products($count);

        if ($count->round === 1) {
            return $products;
        }

        $recount = $count->items()->where('recount_round', $count->round)->pluck('stock_item')->flip();

        return $products->filter(fn (Product $product, string $item): bool => $recount->has($item));
    }

    /**
     * Every item counted or holding stock, with the Tally quantity at the end
     * of the count date, what was counted and the difference. A closed count
     * gives the result kept when it closed.
     *
     * @return array{rows: list<array<string, mixed>>, totals: array<string, mixed>}
     */
    public function comparison(StockCount $count): array
    {
        $rows = $count->status === StockCount::CLOSED ? $this->closedRows($count) : $this->liveRows($count);

        return ['rows' => $rows->values()->all(), 'totals' => $this->totals($rows)];
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function liveRows(StockCount $count): Collection
    {
        $products = $this->products($count);
        $balances = $this->balances->balances($count->company_name, $count->count_date->toDateString());
        $costs = $this->balances->averageCosts($count->company_name, $count->count_date->toDateString());
        $recounts = $count->items()->whereNotNull('recount_round')->pluck('recount_round', 'stock_item');
        $byItem = $count->entries()->with('counter:id,name')->get()->groupBy('stock_item');

        $items = $products->keys()
            ->filter(fn (string $item): bool => $byItem->has($item) || abs($balances[$item]['closing'] ?? 0) > self::TOLERANCE)
            ->values();

        return $items->map(function (string $item) use ($count, $products, $balances, $costs, $recounts, $byItem): array {
            $product = $products[$item];
            $entries = $byItem->get($item, collect());
            $system = (float) ($balances[$item]['closing'] ?? 0);
            $recountRound = $recounts[$item] ?? null;
            $lastRound = $entries->max('round');
            $awaitingRecount = $recountRound !== null && $recountRound > ($lastRound ?? 0);
            $pack = $this->packs->confirmed($product);
            $counted = $this->total($entries->where('round', $lastRound), $pack);

            return $this->row($item, $product, $balances[$item]['unit'] ?? $product->unit, $system, $counted, $costs[$item] ?? null, [
                ...$this->pieces($entries->where('round', $lastRound), $pack),
                'takes_pieces' => $this->packs->takesPieces($product->unit),
                'pack_fixed' => $this->packs->fixed($product) !== null,
                'suggested_pcs_per_unit' => $pack === null ? $this->packs->suggested($product) : null,
                'first_count' => $this->total($entries->where('round', 1), $pack),
                'counted_in_round' => $lastRound,
                'recount_round' => $recountRound,
                'awaiting_recount' => $awaitingRecount && $count->isCounting(),
                'entries' => $entries->count(),
                'counters' => $entries->pluck('counter.name')->filter()->unique()->values()->all(),
            ]);
        });
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function closedRows(StockCount $count): Collection
    {
        $entries = $count->entries()->with('counter:id,name')->get()->groupBy('stock_item');

        return $count->items()->whereNotNull('system_qty')->with('product')->orderBy('stock_item')->get()
            ->map(fn (StockCountItem $item): array => $this->row($item->stock_item, $item->product, $item->unit, (float) $item->system_qty, $item->counted_qty, $item->unit_cost, [
                ...$this->pieces(($all = $entries->get($item->stock_item, collect()))->where('round', $all->max('round')), $item->pcs_per_unit),
                'takes_pieces' => $this->packs->takesPieces($item->unit),
                'pack_fixed' => true,
                'suggested_pcs_per_unit' => null,
                'first_count' => $this->total($all->where('round', 1), $item->pcs_per_unit),
                'counted_in_round' => $entries->get($item->stock_item, collect())->max('round'),
                'recount_round' => $item->recount_round,
                'awaiting_recount' => false,
                'entries' => $entries->get($item->stock_item, collect())->count(),
                'counters' => $entries->get($item->stock_item, collect())->pluck('counter.name')->filter()->unique()->values()->all(),
            ]));
    }

    /**
     * What the entries come to in full units, or null when there are none or
     * they hold loose pieces of a pack whose size is not confirmed.
     *
     * @param  Collection<int, StockCountEntry>  $entries
     */
    private function total(Collection $entries, ?int $pack): ?float
    {
        $pcs = (int) $entries->sum('pcs');

        if ($entries->isEmpty() || ($pcs > 0 && $pack === null)) {
            return null;
        }

        $full = (float) $entries->sum('qty');

        // All of it in pieces, then back in full units to set against Tally.
        return $pcs > 0 ? ($full * $pack + $pcs) / $pack : $full;
    }

    /**
     * @param  Collection<int, StockCountEntry>  $entries
     * @return array{counted_full: float|null, counted_pcs: int, pcs_per_unit: int|null, places: list<string>, entries_without_place: int}
     */
    private function pieces(Collection $entries, ?int $pack): array
    {
        return [
            'counted_full' => $entries->isEmpty() ? null : round((float) $entries->sum('qty'), 4),
            'counted_pcs' => (int) $entries->sum('pcs'),
            'pcs_per_unit' => $pack,
            'places' => $entries->pluck('note')->filter()->unique()->sort()->values()->all(),
            'entries_without_place' => $entries->filter(fn (StockCountEntry $entry): bool => blank($entry->note))->count(),
        ];
    }

    /**
     * Tally keeps a part of a carton to two decimals (0.08 for 1 of 12), so
     * where loose pieces were counted, less than half a piece is rounding.
     */
    private function isRounding(float $difference, int $pcs, ?int $pack): bool
    {
        return abs($difference) < self::TOLERANCE || ($pcs > 0 && $pack !== null && abs($difference) * $pack < 0.5);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function row(string $item, ?Product $product, ?string $unit, float $system, ?float $counted, ?float $unitCost, array $extra): array
    {
        $difference = $counted === null ? null : round($counted - $system, 4);

        return [
            'stock_item' => $item,
            'product' => $product?->only(['id', 'sku', 'part_no', 'name']),
            'category' => $this->mainCategory($product?->category_id),
            'unit' => $unit,
            'system_qty' => round($system, 4),
            'counted_qty' => $counted === null ? null : round($counted, 4),
            'difference' => $difference,
            'unit_cost' => $unitCost === null ? null : round($unitCost, 4),
            'difference_value' => $difference === null || $unitCost === null ? null : round($difference * $unitCost, 2),
            'status' => match (true) {
                $extra['awaiting_recount'] => 'recount',
                $counted === null => $extra['counted_pcs'] > 0 ? 'pack_size' : 'not_counted',
                $this->isRounding($difference, $extra['counted_pcs'], $extra['pcs_per_unit']) => 'matched',
                $difference < 0 => 'short',
                default => 'excess',
            },
            ...$extra,
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function totals(Collection $rows): array
    {
        return [
            'items' => $rows->count(),
            'counted' => $rows->where('entries', '>', 0)->count(),
            'matched' => $rows->where('status', 'matched')->count(),
            'short' => $rows->where('status', 'short')->count(),
            'excess' => $rows->where('status', 'excess')->count(),
            'not_counted' => $rows->where('status', 'not_counted')->count(),
            'recount' => $rows->where('status', 'recount')->count(),
            'pack_size' => $rows->where('status', 'pack_size')->count(),
            'short_value' => round((float) $rows->where('status', 'short')->sum('difference_value'), 2),
            'excess_value' => round((float) $rows->where('status', 'excess')->sum('difference_value'), 2),
        ];
    }

    /**
     * Stops the counting so the manager can look at the differences.
     */
    public function stop(StockCount $count): void
    {
        $this->expect($count, StockCount::COUNTING);
        $count->update(['status' => StockCount::REVIEW]);
    }

    /**
     * Opens a further round for the given items. Only they can be counted in
     * it, and their count in this round replaces the earlier one.
     *
     * @param  list<string>  $items
     */
    public function recount(StockCount $count, array $items): void
    {
        $this->expect($count, StockCount::REVIEW);
        $products = $this->products($count);

        foreach ($items as $item) {
            if (! $products->has($item)) {
                throw ValidationException::withMessages(['stock_items' => "\"$item\" is not in this count."]);
            }
        }

        DB::transaction(function () use ($count, $items, $products): void {
            $round = $count->round + 1;

            foreach ($items as $item) {
                StockCountItem::query()->updateOrCreate(
                    ['stock_count_id' => $count->id, 'stock_item' => $item],
                    ['product_id' => $products[$item]->id, 'recount_round' => $round],
                );
            }

            $count->update(['status' => StockCount::COUNTING, 'round' => $round]);
        });
    }

    /**
     * Opens the current round again, as when counting was stopped too soon.
     */
    public function resume(StockCount $count): void
    {
        $this->expect($count, StockCount::REVIEW);
        $count->update(['status' => StockCount::COUNTING]);
    }

    /**
     * Keeps the result of every item and closes the count. Items nobody
     * counted are kept as not counted, never as nothing found.
     */
    public function close(StockCount $count, User $user): void
    {
        $this->expect($count, StockCount::REVIEW);
        $rows = $this->liveRows($count);
        $unsized = $rows->where('status', 'pack_size')->count();

        if ($unsized > 0) {
            throw ValidationException::withMessages(['status' => "Confirm the pack size of {$unsized} item".($unsized === 1 ? '' : 's').' with loose pieces first.']);
        }

        DB::transaction(function () use ($count, $rows, $user): void {
            foreach ($rows as $row) {
                StockCountItem::query()->updateOrCreate(
                    ['stock_count_id' => $count->id, 'stock_item' => $row['stock_item']],
                    [
                        'product_id' => $row['product']['id'] ?? null,
                        'system_qty' => $row['system_qty'],
                        'counted_qty' => $row['counted_qty'],
                        'difference' => $row['difference'],
                        'unit_cost' => $row['unit_cost'],
                        'unit' => $row['unit'],
                        'pcs_per_unit' => $row['pcs_per_unit'],
                    ],
                );
            }

            $count->update(['status' => StockCount::CLOSED, 'closed_by' => $user->id, 'closed_at' => now()]);
        });
    }

    public function cancel(StockCount $count, User $user): void
    {
        if ($count->isFinished()) {
            throw ValidationException::withMessages(['status' => 'This count is already '.$count->status.'.']);
        }

        $count->update(['status' => StockCount::CANCELLED, 'closed_by' => $user->id, 'closed_at' => now()]);
    }

    /**
     * Adds what a counter found. The item must be open for counting in this round.
     */
    public function addEntry(StockCount $count, User $user, string $item, float $qty, ?int $pcs, ?string $note): StockCountEntry
    {
        $this->expect($count, StockCount::COUNTING);
        $product = $this->countable($count)->get($item);

        if ($product === null) {
            throw ValidationException::withMessages(['stock_item' => $count->round === 1
                ? 'This item is not part of this count.'
                : 'Only the items asked to be counted again can be counted in this round.']);
        }

        return StockCountEntry::query()->create([
            'stock_count_id' => $count->id,
            'round' => $count->round,
            'stock_item' => $item,
            'product_id' => $product->id,
            ...$this->found($product, $qty, $pcs),
            'unit' => $product->unit,
            'note' => $note,
            'counted_by' => $user->id,
        ]);
    }

    /**
     * Full units and loose pieces as an entry keeps them.
     *
     * @return array{qty: float, pcs: int|null}
     */
    public function found(?Product $product, float $qty, ?int $pcs): array
    {
        if ($pcs !== null && $pcs > 0) {
            if (! $this->packs->takesPieces($product?->unit)) {
                throw ValidationException::withMessages(['pcs' => 'This item is not counted in loose pieces.']);
            }

            if (floor($qty) !== $qty) {
                throw ValidationException::withMessages(['qty' => 'With loose pieces, enter only full ones here, without a decimal.']);
            }
        }

        return ['qty' => $qty, 'pcs' => $pcs ?: null];
    }

    /**
     * Confirms how many pieces a full unit of the item holds, on the product,
     * so it holds for every count still open and those to come.
     */
    public function confirmPackSize(StockCount $count, User $user, string $item, int $pieces): void
    {
        if ($count->isFinished()) {
            throw ValidationException::withMessages(['status' => 'This count is already '.$count->status.'.']);
        }

        $product = $this->products($count)->get($item);

        if ($product === null || ! $this->packs->takesPieces($product->unit)) {
            throw ValidationException::withMessages(['stock_item' => 'This item has no pack size to confirm.']);
        }

        if ($this->packs->fixed($product) !== null) {
            throw ValidationException::withMessages(['stock_item' => 'The pack size of this item comes from Tally.']);
        }

        $product->confirmPcsPerUnit($pieces, $user->id);
    }

    /**
     * Whether the entry can still be changed: by its counter, in the round
     * that is being counted.
     */
    public function canChange(StockCountEntry $entry, User $user): bool
    {
        $count = $entry->stockCount;

        return $entry->counted_by === $user->id && $count->isCounting() && $entry->round === $count->round;
    }

    private function expect(StockCount $count, string $status): void
    {
        if ($count->status !== $status) {
            throw ValidationException::withMessages(['status' => match ($status) {
                StockCount::COUNTING => 'Counting is not open on this count.',
                default => 'Stop the counting first.',
            }.' (It is '.$count->status.'.)']);
        }
    }

    /**
     * The top-level group a category sits under, from every category read
     * once, so a long list asks the database nothing more.
     *
     * @return array{id: int, name: string}|null
     */
    private function mainCategory(?int $categoryId): ?array
    {
        $this->categories ??= ProductCategory::query()->get(['id', 'name', 'parent_id'])->keyBy('id');
        $category = $this->categories->get($categoryId);
        $seen = [];

        while ($category !== null && $category->parent_id !== null && $this->categories->has($category->parent_id) && ! isset($seen[$category->id])) {
            $seen[$category->id] = true;
            $category = $this->categories->get($category->parent_id);
        }

        return $category?->only(['id', 'name']);
    }
}
