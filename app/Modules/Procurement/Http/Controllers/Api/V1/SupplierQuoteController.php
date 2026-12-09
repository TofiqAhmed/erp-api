<?php

namespace App\Modules\Procurement\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Access\Services\ScopeResolver;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Currency;
use App\Modules\Procurement\Http\Requests\SaveSupplierQuoteRequest;
use App\Modules\Procurement\Http\Resources\SupplierQuoteResource;
use App\Modules\Procurement\Models\Product;
use App\Modules\Procurement\Models\Supplier;
use App\Modules\Procurement\Models\SupplierQuote;
use App\Modules\Procurement\Models\SupplierQuoteItem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class SupplierQuoteController extends Controller
{
    private const QUOTE_RELATIONS = ['supplier:id,code,name', 'branch:id,name,code', 'currency:id,code,symbol', 'createdBy:id,name', 'items.product:id,sku,part_no,name,unit'];

    public function __construct(private readonly ScopeResolver $scopeResolver) {}

    /**
     * Every priced item across all quotes, one row each, so a product or a
     * supplier can be found by filtering. Newest first unless sorted by price.
     */
    public function index(Request $request): JsonResponse
    {
        $this->authorizeView($request);

        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'product_id' => ['nullable', 'integer'],
            'supplier_id' => ['nullable', 'integer'],
            'channel' => ['nullable', 'string', 'in:'.implode(',', SupplierQuote::CHANNELS)],
            'price_basis' => ['nullable', 'string', 'in:'.implode(',', SupplierQuoteItem::PRICE_BASES)],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'valid_only' => ['nullable', 'boolean'],
            'sort' => ['nullable', 'string', 'in:newest,price_asc,price_desc'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $query = $this->lines($request)
            ->when($filters['product_id'] ?? null, fn (Builder $q, $id) => $q->where('supplier_quote_items.product_id', $id))
            ->when($filters['supplier_id'] ?? null, fn (Builder $q, $id) => $q->where('supplier_quotes.supplier_id', $id))
            ->when($filters['channel'] ?? null, fn (Builder $q, $channel) => $q->where('supplier_quotes.channel', $channel))
            ->when($filters['price_basis'] ?? null, fn (Builder $q, $basis) => $q->where('supplier_quote_items.price_basis', $basis))
            ->when($filters['from'] ?? null, fn (Builder $q, $date) => $q->whereDate('supplier_quotes.quoted_at', '>=', $date))
            ->when($filters['to'] ?? null, fn (Builder $q, $date) => $q->whereDate('supplier_quotes.quoted_at', '<=', $date))
            ->when($filters['valid_only'] ?? false, fn (Builder $q) => $this->onlyValid($q))
            ->when($filters['search'] ?? null, fn (Builder $q, $term) => $this->search($q, $term));

        match ($filters['sort'] ?? 'newest') {
            'price_asc' => $query->orderByRaw('supplier_quote_items.price * supplier_quotes.exchange_rate_to_sar asc'),
            'price_desc' => $query->orderByRaw('supplier_quote_items.price * supplier_quotes.exchange_rate_to_sar desc'),
            default => $query->orderByDesc('supplier_quotes.quoted_at')->orderByDesc('supplier_quote_items.id'),
        };

        $page = $query->paginate($filters['per_page'] ?? 50);

        return response()->json([
            'data' => $page->getCollection()->map(fn (SupplierQuoteItem $item) => $this->lineRow($item))->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    /**
     * Who quoted a product and at what rate, cheapest first, split by price
     * basis (per MT, per bag, per carton) because those can't be compared.
     * By default only each supplier's latest quote counts, since an old quote
     * from the same supplier has been superseded.
     */
    public function compare(Request $request): JsonResponse
    {
        $this->authorizeView($request);

        $filters = $request->validate([
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'latest_only' => ['nullable', 'boolean'],
            'valid_only' => ['nullable', 'boolean'],
        ]);

        $items = $this->lines($request)
            ->where('supplier_quote_items.product_id', $filters['product_id'])
            ->when($filters['valid_only'] ?? false, fn (Builder $q) => $this->onlyValid($q))
            ->get();

        if ($request->boolean('latest_only', true)) {
            $items = $this->latestPerSupplier($items);
        }

        $groups = $items
            ->groupBy('price_basis')
            ->map(function (Collection $group, string $basis): array {
                $rows = $group
                    ->map(fn (SupplierQuoteItem $item) => $this->lineRow($item))
                    ->sortBy('price_sar')
                    ->values();
                $lowest = (float) $rows->first()['price_sar'];

                return [
                    'price_basis' => $basis,
                    'suppliers_count' => $rows->pluck('supplier.id')->unique()->count(),
                    'lowest_sar' => $lowest,
                    'highest_sar' => (float) $rows->last()['price_sar'],
                    'quotes' => $rows->map(fn (array $row, int $index) => [
                        ...$row,
                        'rank' => $index + 1,
                        'is_lowest' => $index === 0,
                        'above_lowest_pct' => $lowest > 0 ? round(($row['price_sar'] - $lowest) / $lowest * 100, 1) : null,
                    ])->all(),
                ];
            })
            ->sortBy(fn (array $group) => array_search($group['price_basis'], SupplierQuoteItem::PRICE_BASES, true))
            ->values();

        return response()->json([
            'product' => Product::query()->whereKey($filters['product_id'])->first(['id', 'sku', 'part_no', 'name', 'unit']),
            'groups' => $groups,
        ]);
    }

    /**
     * One row per product (and price basis): the cheapest current offer, how
     * many suppliers are quoting and how far apart they are. The report to
     * decide from, without opening each product.
     */
    public function best(Request $request): JsonResponse
    {
        $this->authorizeView($request);

        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'supplier_id' => ['nullable', 'integer'],
            'price_basis' => ['nullable', 'string', 'in:'.implode(',', SupplierQuoteItem::PRICE_BASES)],
            'valid_only' => ['nullable', 'boolean'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $items = $this->lines($request)
            ->when($filters['price_basis'] ?? null, fn (Builder $q, $basis) => $q->where('supplier_quote_items.price_basis', $basis))
            ->when($filters['search'] ?? null, fn (Builder $q, $term) => $this->productSearch($q, $term))
            ->when($request->boolean('valid_only', true), fn (Builder $q) => $this->onlyValid($q))
            ->get();

        $rows = $this->latestPerSupplier($items)
            ->groupBy(fn (SupplierQuoteItem $item) => "{$item->product_id}|{$item->price_basis}")
            ->map(function (Collection $group): array {
                $offers = $group->map(fn (SupplierQuoteItem $item) => $this->lineRow($item))->sortBy('price_sar')->values();
                $best = $offers->first();
                $highest = (float) $offers->last()['price_sar'];

                return [
                    'product' => $best['product'],
                    'price_basis' => $best['price_basis'],
                    'suppliers_count' => $offers->pluck('supplier.id')->unique()->count(),
                    'best' => $best,
                    'highest_sar' => $highest,
                    'spread_pct' => $best['price_sar'] > 0 ? round(($highest - $best['price_sar']) / $best['price_sar'] * 100, 1) : null,
                    // Whether the cheapest offer is the supplier asked about.
                    'best_is_filtered_supplier' => null,
                ];
            })
            ->sortBy(fn (array $row) => mb_strtolower((string) ($row['product']['name'] ?? '')))
            ->values();

        if ($filters['supplier_id'] ?? null) {
            // Only products this supplier has an offer on, and whether they're the cheapest.
            $supplierId = (int) $filters['supplier_id'];
            $ids = $items->where('quote.supplier_id', $supplierId)->map(fn (SupplierQuoteItem $item) => "{$item->product_id}|{$item->price_basis}")->unique();
            $rows = $rows
                ->filter(fn (array $row) => $ids->contains("{$row['product']['id']}|{$row['price_basis']}"))
                ->map(fn (array $row) => [...$row, 'best_is_filtered_supplier' => $row['best']['supplier']['id'] === $supplierId])
                ->values();
        }

        $perPage = $filters['per_page'] ?? 50;
        $page = new LengthAwarePaginator(
            $rows->forPage((int) ($filters['page'] ?? 1), $perPage)->values(),
            $rows->count(),
            $perPage,
            (int) ($filters['page'] ?? 1),
        );

        return response()->json([
            'summary' => [
                'products' => $rows->pluck('product.id')->unique()->count(),
                'suppliers' => $items->pluck('quote.supplier_id')->unique()->count(),
                'quotes' => $items->pluck('supplier_quote_id')->unique()->count(),
            ],
            'data' => $page->items(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function show(Request $request, SupplierQuote $supplierQuote): JsonResponse
    {
        $this->authorizeView($request);

        return (new SupplierQuoteResource($supplierQuote->load(self::QUOTE_RELATIONS)))->response();
    }

    public function store(SaveSupplierQuoteRequest $request): JsonResponse
    {
        $data = $request->validated();
        $this->ensureBranchIsAccessible($request, (int) $data['branch_id']);

        $quote = DB::transaction(function () use ($data, $request) {
            $quote = SupplierQuote::create([
                ...$this->headerData($data),
                'created_by' => $request->user()->id,
            ]);
            $quote->items()->createMany($data['items']);

            return $quote;
        });

        return (new SupplierQuoteResource($quote->load(self::QUOTE_RELATIONS)))->response()->setStatusCode(201);
    }

    public function update(SaveSupplierQuoteRequest $request, SupplierQuote $supplierQuote): JsonResponse
    {
        $data = $request->validated();
        $this->ensureBranchIsAccessible($request, (int) $data['branch_id']);

        DB::transaction(function () use ($data, $supplierQuote) {
            $supplierQuote->update($this->headerData($data));
            $supplierQuote->items()->delete();
            $supplierQuote->items()->createMany($data['items']);
        });

        return (new SupplierQuoteResource($supplierQuote->load(self::QUOTE_RELATIONS)))->response();
    }

    public function destroy(Request $request, SupplierQuote $supplierQuote): JsonResponse
    {
        abort_unless($request->user()->can('quotes.manage'), 403);

        $supplierQuote->delete();

        return response()->json(status: 204);
    }

    private function authorizeView(Request $request): void
    {
        abort_unless($request->user()->can('quotes.view') || $request->user()->can('quotes.manage'), 403);
    }

    private function ensureBranchIsAccessible(Request $request, int $branchId): void
    {
        $allowed = $this->scopeResolver->accessibleBranchIds($request->user());

        abort_if($allowed !== null && ! in_array($branchId, $allowed, true), 403, 'You can only record quotes for your own branches.');
    }

    /**
     * The quote header columns, with company from the branch and the rate
     * taken from the currency when none was typed in.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function headerData(array $data): array
    {
        $header = collect($data)->except('items')->all();

        $header['company_id'] = Branch::query()->findOrFail($data['branch_id'])->company_id;
        $header['exchange_rate_to_sar'] = $data['exchange_rate_to_sar']
            ?? Currency::query()->findOrFail($data['currency_id'])->exchange_rate_to_sar
            ?? 1;

        return $header;
    }

    /**
     * Quote items joined to their quote, limited to the user's branches.
     * (The join sidesteps the quote's own scope, so it is applied here.)
     *
     * @return Builder<SupplierQuoteItem>
     */
    private function lines(Request $request): Builder
    {
        $branchIds = $this->scopeResolver->accessibleBranchIds($request->user());

        return SupplierQuoteItem::query()
            ->join('supplier_quotes', 'supplier_quotes.id', '=', 'supplier_quote_items.supplier_quote_id')
            ->select('supplier_quote_items.*')
            ->when($branchIds !== null, fn (Builder $q) => $q->whereIn('supplier_quotes.branch_id', $branchIds))
            ->with(['product:id,sku,part_no,name,unit', 'quote.supplier:id,code,name', 'quote.currency:id,code,symbol', 'quote.branch:id,name,code', 'quote.createdBy:id,name']);
    }

    /**
     * @param  Builder<SupplierQuoteItem>  $query
     */
    private function onlyValid(Builder $query): void
    {
        $query->where(fn (Builder $q) => $q
            ->whereNull('supplier_quotes.valid_until')
            ->orWhereDate('supplier_quotes.valid_until', '>=', today()->toDateString()));
    }

    /**
     * @param  Builder<SupplierQuoteItem>  $query
     */
    private function productSearch(Builder $query, string $term): void
    {
        $like = '%'.addcslashes($term, '%_\\').'%';

        $query->whereIn('supplier_quote_items.product_id', Product::query()->select('id')->where(fn (Builder $product) => $product
            ->where('name', 'like', $like)
            ->orWhere('part_no', 'like', $like)
            ->orWhere('sku', 'like', $like)));
    }

    /**
     * Product name/code or supplier name.
     *
     * @param  Builder<SupplierQuoteItem>  $query
     */
    private function search(Builder $query, string $term): void
    {
        $like = '%'.addcslashes($term, '%_\\').'%';

        $query->where(fn (Builder $match) => $match
            ->whereIn('supplier_quote_items.product_id', Product::query()->select('id')->where(fn (Builder $product) => $product
                ->where('name', 'like', $like)
                ->orWhere('part_no', 'like', $like)
                ->orWhere('sku', 'like', $like)))
            ->orWhereIn('supplier_quotes.supplier_id', Supplier::query()->select('id')->where('name', 'like', $like)));
    }

    /**
     * Keeps each supplier's most recent quote per product, price basis and
     * incoterm (a FOB and a CIF offer are different offers).
     *
     * @param  Collection<int, SupplierQuoteItem>  $items
     * @return Collection<int, SupplierQuoteItem>
     */
    private function latestPerSupplier(Collection $items): Collection
    {
        return $items
            ->sort(fn (SupplierQuoteItem $a, SupplierQuoteItem $b) => [$b->quote->quoted_at->toDateString(), $b->id] <=> [$a->quote->quoted_at->toDateString(), $a->id])
            ->unique(fn (SupplierQuoteItem $item) => "{$item->product_id}|{$item->quote->supplier_id}|{$item->price_basis}|{$item->quote->incoterm}")
            ->values();
    }

    /**
     * @return array<string, mixed>
     */
    private function lineRow(SupplierQuoteItem $item): array
    {
        $quote = $item->quote;

        return [
            'id' => $item->id,
            'quote_id' => $quote->id,
            'quoted_at' => $quote->quoted_at->toDateString(),
            'age_days' => (int) $quote->quoted_at->diffInDays(today()),
            'valid_until' => $quote->valid_until?->toDateString(),
            'is_valid' => $quote->isValid(),
            'channel' => $quote->channel,
            'contact_person' => $quote->contact_person,
            'incoterm' => $quote->incoterm,
            'payment_days' => $quote->payment_days,
            'shipping_days' => $quote->shipping_days,
            'reference' => $quote->reference,
            'supplier' => $quote->supplier?->only(['id', 'code', 'name']),
            'branch' => $quote->branch?->only(['id', 'name', 'code']),
            'recorded_by' => $quote->createdBy?->name,
            'product' => $item->product?->only(['id', 'sku', 'part_no', 'name', 'unit']),
            'price' => (float) $item->price,
            'price_basis' => $item->price_basis,
            'currency' => $quote->currency?->code,
            // The cost typed in SAR wins; otherwise the price converted at the quote's rate.
            'price_sar' => $item->cost_sar !== null
                ? round((float) $item->cost_sar, 4)
                : round((float) $item->price * (float) $quote->exchange_rate_to_sar, 4),
            'cost_sar' => $item->cost_sar === null ? null : (float) $item->cost_sar,
            'notes' => $item->notes ?: $quote->notes,
        ];
    }
}
