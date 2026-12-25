<?php

namespace App\Modules\Inventory\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Inventory\Models\StockCount;
use App\Modules\Inventory\Models\StockCountEntry;
use App\Modules\Inventory\Services\PackSizeService;
use App\Modules\Inventory\Services\StockCountService;
use App\Modules\Notifications\Notifications\AppNotification;
use App\Modules\Notifications\Services\Notifier;
use App\Modules\Procurement\Models\Product;
use App\Modules\TallySync\Services\TallyCompanyContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Stock counts. Managers (stock-counts.manage) open a count for a date, watch
 * what is counted against the Tally stock, ask for items to be counted again
 * and close it. Counters (stock-counts.count) see an open count once its date
 * has come and enter what they find, blind: they never see the Tally
 * quantity. stock-counts.view sees the results without changing anything.
 */
class StockCountController extends Controller
{
    private const ENTRY_RELATIONS = ['counter:id,name', 'product:id,name,part_no,sku,unit,pcs_per_unit,tally_guid'];

    public function __construct(
        private readonly StockCountService $counts,
        private readonly TallyCompanyContext $context,
        private readonly Notifier $notifier,
        private readonly PackSizeService $packs,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($this->canSeeAny($user) && $this->context->canSee($user), 403);

        $counts = StockCount::query()
            ->with(['creator:id,name', 'warehouse:id,name', 'category:id,name'])
            ->withCount('entries')
            ->when(! $this->canSeeResults($user), fn ($query) => $query
                ->where('status', StockCount::COUNTING)
                ->whereDate('count_date', '<=', today()))
            ->when($request->query('status'), fn ($query, string $status) => $query->where('status', $status))
            ->orderByRaw("case when status in ('counting', 'review') then 0 else 1 end")
            ->orderByDesc('count_date')
            ->orderByDesc('id')
            ->limit(200)
            ->get();

        return response()->json(['data' => $counts->map(fn (StockCount $count): array => $this->summary($count, $user))]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->can('stock-counts.manage') && $this->context->canSee($user), 403);

        $company = $this->context->tallyCompany();
        abort_if($company === null, 422, 'No Tally company has reported yet, so there is no stock to count against.');

        $data = $request->validate([
            'title' => ['nullable', 'string', 'max:255'],
            'count_date' => ['required', 'date_format:Y-m-d'],
            'warehouse_id' => ['nullable', 'integer', 'exists:warehouses,id'],
            'category_id' => ['nullable', 'integer', 'exists:product_categories,id'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $count = StockCount::query()->create([
            ...$data,
            'title' => $data['title'] ?: 'Stock count '.$data['count_date'],
            'reference' => $this->counts->nextReference(),
            'company_name' => $company,
            'status' => StockCount::COUNTING,
            'round' => 1,
            'created_by' => $user->id,
        ]);

        $this->tellCounters($count, 'Stock count open', "{$count->reference}: {$count->title}. Count date {$count->count_date->toDateString()}.");

        return response()->json(['data' => $this->summary($count->load(['creator:id,name', 'warehouse:id,name', 'category:id,name']), $user)], 201);
    }

    public function show(Request $request, StockCount $stockCount): JsonResponse
    {
        $user = $request->user();
        $this->authorizeCount($user, $stockCount);

        $stockCount->load(['creator:id,name', 'closer:id,name', 'warehouse:id,name', 'category:id,name'])->loadCount('entries');

        return response()->json(['data' => [
            ...$this->summary($stockCount, $user),
            'comparison' => $this->canSeeResults($user) ? $this->counts->comparison($stockCount) : null,
        ]]);
    }

    public function stop(Request $request, StockCount $stockCount): JsonResponse
    {
        $this->authorizeManage($request->user(), $stockCount);
        $this->counts->stop($stockCount);

        return $this->show($request, $stockCount);
    }

    public function resume(Request $request, StockCount $stockCount): JsonResponse
    {
        $this->authorizeManage($request->user(), $stockCount);
        $this->counts->resume($stockCount);

        return $this->show($request, $stockCount);
    }

    public function recount(Request $request, StockCount $stockCount): JsonResponse
    {
        $this->authorizeManage($request->user(), $stockCount);

        $data = $request->validate([
            'stock_items' => ['required', 'array', 'min:1', 'max:2000'],
            'stock_items.*' => ['required', 'string', 'distinct', 'max:255'],
        ]);

        $this->counts->recount($stockCount, $data['stock_items']);
        $items = count($data['stock_items']);
        $this->tellCounters($stockCount, 'Recount needed', "{$stockCount->reference}: please count {$items} item".($items === 1 ? '' : 's').' again.');

        return $this->show($request, $stockCount);
    }

    public function packSize(Request $request, StockCount $stockCount): JsonResponse
    {
        $this->authorizeManage($request->user(), $stockCount);

        $data = $request->validate([
            'stock_item' => ['required', 'string', 'max:255'],
            'pcs_per_unit' => ['required', 'integer', 'min:'.PackSizeService::MIN, 'max:'.PackSizeService::MAX],
        ]);

        $this->counts->confirmPackSize($stockCount, $request->user(), $data['stock_item'], (int) $data['pcs_per_unit']);

        return $this->show($request, $stockCount);
    }

    public function close(Request $request, StockCount $stockCount): JsonResponse
    {
        $this->authorizeManage($request->user(), $stockCount);
        $this->counts->close($stockCount, $request->user());

        return $this->show($request, $stockCount);
    }

    public function cancel(Request $request, StockCount $stockCount): JsonResponse
    {
        $this->authorizeManage($request->user(), $stockCount);
        $this->counts->cancel($stockCount, $request->user());

        return $this->show($request, $stockCount);
    }

    /**
     * Deletes a count with all its entries and result. Needs its own
     * permission, as nothing of the count is left afterwards.
     */
    public function destroy(Request $request, StockCount $stockCount): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->can('stock-counts.delete') && $this->context->canSee($user), 403);

        $stockCount->delete();

        return response()->json(status: 204);
    }

    /**
     * Items a counter can count now, found by name or part number, with what
     * they have entered of each in this round.
     */
    public function items(Request $request, StockCount $stockCount): JsonResponse
    {
        $user = $request->user();
        $this->authorizeCounting($user, $stockCount);

        $search = Str::lower(trim((string) $request->query('search', '')));
        $mine = $stockCount->entries()->where('round', $stockCount->round)->where('counted_by', $user->id)
            ->groupBy('stock_item')->toBase()->selectRaw('stock_item, sum(qty) as qty, sum(pcs) as pcs')->get()->keyBy('stock_item');

        $items = $this->counts->countable($stockCount)
            ->filter(fn (Product $product, string $item): bool => $search === ''
                || Str::containsAll(Str::lower($item.' '.$product->name.' '.$product->part_no.' '.$product->sku), preg_split('/\s+/', $search) ?: []))
            ->sortBy(fn (Product $product): string => $product->name)
            ->take(30)
            ->map(fn (Product $product, string $item): array => [
                'stock_item' => $item,
                'product' => $product->only(['id', 'sku', 'part_no', 'name']),
                'unit' => $product->unit,
                'my_qty' => isset($mine[$item]) ? (float) $mine[$item]->qty : null,
                'my_pcs' => isset($mine[$item]) ? (int) $mine[$item]->pcs : 0,
                'takes_pieces' => $this->packs->takesPieces($product->unit),
                'pcs_per_unit' => $this->packs->confirmed($product),
            ])
            ->values();

        return response()->json(['data' => $items]);
    }

    /**
     * A counter's own entries in the round being counted; for managers, every
     * entry (of one item, with ?stock_item=).
     */
    public function entries(Request $request, StockCount $stockCount): JsonResponse
    {
        $user = $request->user();
        $this->authorizeCount($user, $stockCount);
        // Someone who sees the results still counts from their own list.
        $all = $this->canSeeResults($user) && ! $request->boolean('mine');

        $entries = $stockCount->entries()
            ->with(self::ENTRY_RELATIONS)
            ->when(! $all, fn ($query) => $query->where('counted_by', $user->id)->where('round', $stockCount->round))
            ->when($request->query('stock_item'), fn ($query, string $item) => $query->where('stock_item', $item))
            ->latest('id')
            ->limit(1000)
            ->get();

        return response()->json(['data' => $entries->map(fn (StockCountEntry $entry): array => $this->entry($entry, $user))]);
    }

    public function storeEntry(Request $request, StockCount $stockCount): JsonResponse
    {
        $user = $request->user();
        $this->authorizeCounting($user, $stockCount);

        $data = $request->validate(['stock_item' => ['required', 'string', 'max:255'], ...$this->entryRules()]);

        $entry = $this->counts->addEntry(
            $stockCount, $user, $data['stock_item'], (float) $data['qty'],
            isset($data['pcs']) ? (int) $data['pcs'] : null,
            $data['note'] ?? null,
        );

        return response()->json(['data' => $this->entry($entry->load(self::ENTRY_RELATIONS), $user)], 201);
    }

    public function updateEntry(Request $request, StockCountEntry $entry): JsonResponse
    {
        $user = $request->user();
        $this->authorizeCounting($user, $entry->stockCount);
        abort_unless($this->counts->canChange($entry, $user), 403, 'Only your own entries of the round being counted can be changed.');

        $data = $request->validate($this->entryRules());

        $entry->update([
            ...$this->counts->found(
                $entry->product, (float) $data['qty'],
                isset($data['pcs']) ? (int) $data['pcs'] : null,
            ),
            'note' => $data['note'] ?? null,
        ]);

        return response()->json(['data' => $this->entry($entry->load(self::ENTRY_RELATIONS), $user)]);
    }

    /**
     * @return array<string, list<string>>
     */
    private function entryRules(): array
    {
        return [
            'qty' => ['required', 'numeric', 'min:0', 'max:999999999'],
            'pcs' => ['nullable', 'integer', 'min:0', 'max:9999999'],
            'note' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function destroyEntry(Request $request, StockCountEntry $entry): JsonResponse
    {
        $user = $request->user();
        $this->authorizeCounting($user, $entry->stockCount);
        abort_unless($this->counts->canChange($entry, $user), 403, 'Only your own entries of the round being counted can be removed.');

        $entry->delete();

        return response()->json(status: 204);
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(StockCount $count, User $user): array
    {
        return [
            'id' => $count->id,
            'reference' => $count->reference,
            'title' => $count->title,
            'count_date' => $count->count_date->toDateString(),
            'status' => $count->status,
            'round' => $count->round,
            'notes' => $count->notes,
            'warehouse' => $count->warehouse?->only(['id', 'name']),
            'category' => $count->category?->only(['id', 'name']),
            'created_by' => $count->creator?->only(['id', 'name']),
            'closed_by' => $count->closer?->only(['id', 'name']),
            'closed_at' => $count->closed_at,
            'created_at' => $count->created_at,
            'entries_count' => $this->canSeeResults($user) ? $count->entries_count : null,
            'can_count' => $this->countingOpenFor($user, $count),
            'can_manage' => $user->can('stock-counts.manage'),
            'can_delete' => $user->can('stock-counts.delete'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function entry(StockCountEntry $entry, User $user): array
    {
        return [
            'id' => $entry->id,
            'round' => $entry->round,
            'stock_item' => $entry->stock_item,
            'product' => $entry->product?->only(['id', 'sku', 'part_no', 'name']),
            'qty' => $entry->qty,
            'pcs' => $entry->pcs,
            'takes_pieces' => $this->packs->takesPieces($entry->unit),
            'pcs_per_unit' => $this->packs->confirmed($entry->product),

            'unit' => $entry->unit,
            'note' => $entry->note,
            'counted_by' => $entry->counter?->only(['id', 'name']),
            'created_at' => $entry->created_at,
            'updated_at' => $entry->updated_at,
            'can_change' => $this->counts->canChange($entry, $user),
        ];
    }

    private function canSeeAny(User $user): bool
    {
        return $user->can('stock-counts.count') || $this->canSeeResults($user);
    }

    private function canSeeResults(User $user): bool
    {
        return $user->can('stock-counts.manage') || $user->can('stock-counts.view');
    }

    /**
     * Counting is open to a counter once the count date has come.
     */
    private function countingOpenFor(User $user, StockCount $count): bool
    {
        return $user->can('stock-counts.count') && $count->isCounting() && ! $count->count_date->isFuture();
    }

    private function authorizeCount(User $user, StockCount $count): void
    {
        abort_unless($this->context->canSee($user), 403);
        abort_unless($this->canSeeResults($user) || $this->countingOpenFor($user, $count), $this->canSeeAny($user) ? 404 : 403);
    }

    private function authorizeCounting(User $user, StockCount $count): void
    {
        abort_unless($this->context->canSee($user), 403);
        abort_unless($user->can('stock-counts.count'), 403);
        abort_unless($this->countingOpenFor($user, $count), 422, $count->count_date->isFuture()
            ? 'Counting opens on '.$count->count_date->toDateString().'.'
            : 'Counting is not open on this count.');
    }

    private function authorizeManage(User $user, StockCount $count): void
    {
        abort_unless($user->can('stock-counts.manage') && $this->context->canSee($user), 403);
    }

    private function tellCounters(StockCount $count, string $title, string $message): void
    {
        if ($count->count_date->isFuture()) {
            return;
        }

        $this->notifier->send(
            $this->notifier->usersAllowedTo('stock-counts.count'),
            new AppNotification('stock-count.open', $title, $message, "/stock-counts/{$count->id}"),
        );
    }
}
