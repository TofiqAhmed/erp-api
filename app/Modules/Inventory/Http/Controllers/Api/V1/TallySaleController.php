<?php

namespace App\Modules\Inventory\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Inventory\Services\TallyProductLookup;
use App\Modules\TallySync\Models\TallySale;
use App\Modules\TallySync\Models\TallyStockLine;
use App\Modules\TallySync\Models\TallyVoucher;
use App\Modules\TallySync\Services\TallyCompanyContext;
use App\Modules\TallySync\Services\TallyStockAndSalesWriter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Sales as Tally records them: every invoice and sales return (vouchers
 * made from Tally's Sales and Credit Note types). Read only: sales are
 * entered in Tally and reach the ERP through the Tally sync.
 */
class TallySaleController extends Controller
{
    public function __construct(
        private readonly TallyCompanyContext $context,
        private readonly TallyStockAndSalesWriter $writer,
        private readonly TallyProductLookup $products,
    ) {}

    /**
     * Invoices and returns, newest first, with the totals of everything the
     * filters match.
     */
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->canAny(['inventory.view', 'sales.view']), 403);

        $filters = $request->validate([
            'filter.from' => ['nullable', 'date'],
            'filter.to' => ['nullable', 'date'],
            'filter.kind' => ['nullable', 'array'],
            'filter.kind.*' => ['in:'.TallySale::KIND_SALE.','.TallySale::KIND_RETURN],
            'filter.voucher_type' => ['nullable', 'array'],
            'filter.voucher_type.*' => ['string', 'max:255'],
            'filter.search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ])['filter'] ?? [];

        $company = $this->company($request);

        $query = TallySale::query()
            ->where('company_name', $company)
            ->when($filters['from'] ?? null, fn (Builder $q, string $from) => $q->where('voucher_date', '>=', $from))
            ->when($filters['to'] ?? null, fn (Builder $q, string $to) => $q->where('voucher_date', '<=', $to))
            ->when($filters['kind'] ?? null, fn (Builder $q, array $kinds) => $q->whereIn('kind', $kinds))
            ->when($filters['voucher_type'] ?? null, fn (Builder $q, array $types) => $q->whereIn('voucher_type', $types))
            ->when(trim($filters['search'] ?? '') !== '', function (Builder $q) use ($filters): void {
                $term = '%'.addcslashes(trim($filters['search']), '%_\\').'%';
                $q->where(fn (Builder $q) => $q->where('voucher_number', 'like', $term)->orWhere('party', 'like', $term)->orWhere('party_ledger', 'like', $term));
            });

        $totals = (clone $query)->toBase()
            ->selectRaw('kind, count(*) as vouchers, sum(amount) as amount, sum(vat) as vat')
            ->groupBy('kind')
            ->get()
            ->keyBy('kind');

        $sum = fn (string $kind, string $column): float => round((float) ($totals[$kind]->{$column} ?? 0), 2);

        $page = $query->orderByDesc('voucher_date')->orderByDesc('tally_voucher_id')->paginate($request->integer('per_page', 15));

        return response()->json([
            'data' => $page->getCollection()->map(fn (TallySale $sale): array => $this->summary($sale))->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'totals' => [
                    'sales' => $sum(TallySale::KIND_SALE, 'amount'),
                    'returns' => $sum(TallySale::KIND_RETURN, 'amount'),
                    'net' => round($sum(TallySale::KIND_SALE, 'amount') - $sum(TallySale::KIND_RETURN, 'amount'), 2),
                    'vat' => round($sum(TallySale::KIND_SALE, 'vat') - $sum(TallySale::KIND_RETURN, 'vat'), 2),
                    'invoices' => (int) ($totals[TallySale::KIND_SALE]->vouchers ?? 0),
                    'return_vouchers' => (int) ($totals[TallySale::KIND_RETURN]->vouchers ?? 0),
                ],
                'voucher_types' => TallySale::query()->where('company_name', $company)->distinct()->orderBy('voucher_type')->get(['voucher_type', 'kind'])
                    ->map(fn (TallySale $type): array => ['name' => $type->voucher_type, 'kind' => $type->kind]),
            ],
        ]);
    }

    /**
     * One invoice or return with its item lines and tax.
     */
    public function show(Request $request, TallyVoucher $voucher): JsonResponse
    {
        abort_unless($request->user()->canAny(['inventory.view', 'sales.view']), 403);

        $sale = TallySale::query()->where('company_name', $this->company($request))->where('tally_voucher_id', $voucher->id)->first();
        abort_if($sale === null, 404);

        $lines = TallyStockLine::query()->where('tally_voucher_id', $voucher->id)->orderBy('id')->get();
        $products = $this->products->byItemName($voucher->company_name, $lines->pluck('stock_item')->unique()->values()->all());

        return response()->json([
            ...$this->summary($sale),
            'narration' => $voucher->payload['narration'] ?? null,
            'entered_by' => $voucher->payload['entered_by'] ?? null,
            'round_off' => $this->writer->ledgerAmount($voucher->payload ?? [], 'Round Off'),
            'lines' => $lines->map(fn (TallyStockLine $line): array => [
                'stock_item' => $line->stock_item,
                'product' => $products->get($line->stock_item)?->only(['id', 'name', 'part_no']),
                'qty' => abs((float) $line->qty),
                'unit' => $line->unit,
                'rate' => $line->rate === null ? null : (float) $line->rate,
                'amount' => $line->amount === null ? null : (float) $line->amount,
                'godown' => $line->godown,
            ])->values(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(TallySale $sale): array
    {
        return [
            'id' => $sale->tally_voucher_id,
            'voucher_date' => $sale->voucher_date?->format('Y-m-d'),
            'voucher_number' => $sale->voucher_number,
            'voucher_type' => $sale->voucher_type,
            'kind' => $sale->kind,
            'party' => $sale->party,
            'party_ledger' => $sale->party_ledger,
            'amount' => round((float) $sale->amount, 2),
            'vat' => $sale->vat === null ? null : round((float) $sale->vat, 2),
            'items' => $sale->items,
        ];
    }

    private function company(Request $request): string
    {
        abort_unless($this->context->canSee($request->user()), 403);

        // Before any Tally company has reported there is simply nothing to list.
        return $this->context->tallyCompany() ?? '';
    }
}
