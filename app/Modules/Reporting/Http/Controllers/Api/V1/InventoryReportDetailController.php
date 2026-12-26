<?php

namespace App\Modules\Reporting\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Inventory\Services\TallyProductLookup;
use App\Modules\Procurement\Models\Product;
use App\Modules\TallySync\Models\TallyMaster;
use App\Modules\TallySync\Models\TallySale;
use App\Modules\TallySync\Models\TallyStockLine;
use App\Modules\TallySync\Services\TallyCompanyContext;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The Tally voucher lines behind a figure of the inventory report: what came
 * in and went out, of one product or of all.
 *
 * Who bought and at what price belongs to the sales report, and who sold to
 * us to the supplier reports, so those are sent only to users who may open
 * them.
 */
class InventoryReportDetailController extends Controller
{
    private const MAX_ROWS = 500;

    private const PURCHASE_TYPES = ['Purchase', 'Debit Note'];

    /** What the lines can be sorted by, with the column to sort on. */
    private const SORTS = [
        'date' => 'tally_stock_lines.voucher_date', 'type' => 'tally_stock_lines.voucher_type', 'number' => 'voucher_number',
        'product' => 'stock_item', 'party' => 'shown_party', 'in' => 'qty_in', 'out' => 'qty_out', 'amount' => 'shown_amount',
    ];

    public function __construct(
        private readonly TallyCompanyContext $context,
        private readonly TallyProductLookup $products,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->can('reports.inventory'), 403);

        $filters = $request->validate([
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after_or_equal:from'],
            'product_id' => ['nullable', 'integer'],
            'kind' => ['nullable', 'string', 'in:sales,purchases,other'],
            'search' => ['nullable', 'string', 'max:255'],
            'sort' => ['nullable', 'string', 'in:'.implode(',', array_keys(self::SORTS))],
            'direction' => ['nullable', 'string', 'in:asc,desc'],
        ]);

        $company = $this->context->tallyCompany();
        $item = isset($filters['product_id']) && $company !== null ? $this->itemName($company, (int) $filters['product_id']) : null;

        if ($company === null || ! $this->context->canSee($user) || (isset($filters['product_id']) && $item === null)) {
            return response()->json(['totals' => ['in' => 0, 'out' => 0, 'vouchers' => 0], 'rows' => [], 'rows_total' => 0]);
        }

        $salesTypes = array_values(TallySale::BASE_TYPES);
        $hiddenAmounts = $user->can('reports.sales') ? [] : $salesTypes;
        $hiddenParties = [...$hiddenAmounts, ...($this->seesSuppliers($user) ? [] : self::PURCHASE_TYPES)];

        $lines = TallyStockLine::query()
            ->join('tally_vouchers', 'tally_vouchers.id', '=', 'tally_stock_lines.tally_voucher_id')
            ->where('tally_stock_lines.company_name', $company)
            ->whereBetween('tally_stock_lines.voucher_date', [
                Carbon::parse($filters['from'])->toDateString(),
                Carbon::parse($filters['to'])->toDateString(),
            ])
            ->when($item, fn (Builder $query, string $name) => $query->where('stock_item', $name))
            ->when($filters['kind'] ?? null, fn (Builder $query, string $kind) => match ($kind) {
                'sales' => $query->whereIn('base_type', $salesTypes),
                'purchases' => $query->where('base_type', 'Purchase')->where('qty', '!=', 0),
                default => $query->whereNotIn('base_type', [...$salesTypes, 'Purchase']),
            })
            ->when($filters['search'] ?? null, function (Builder $query, string $search) use ($hiddenParties): void {
                $like = '%'.addcslashes($search, '\\%_').'%';

                $query->where(fn (Builder $q) => $q
                    ->where('voucher_number', 'like', $like)
                    ->orWhere('stock_item', 'like', $like)
                    ->orWhere(fn (Builder $party) => $party->where('party_ledger', 'like', $like)->whereNotIn('base_type', $hiddenParties)));
            });

        // A physical count states what is there; it moves nothing.
        $in = 'case when is_physical_count = 0 and qty > 0 then qty else 0 end';
        $out = 'case when is_physical_count = 0 and qty < 0 then -qty else 0 end';
        $totals = (clone $lines)->toBase()
            ->selectRaw("sum($in) as qty_in, sum($out) as qty_out, count(*) as line_count, count(distinct tally_voucher_id) as vouchers")
            ->first();

        $rows = (clone $lines)->toBase()
            ->select(['tally_stock_lines.id', 'tally_stock_lines.voucher_date', 'tally_stock_lines.voucher_type', 'base_type', 'voucher_number', 'stock_item', 'godown', 'unit', 'is_physical_count', 'qty'])
            ->selectRaw("$in as qty_in, $out as qty_out")
            ->selectRaw($this->unlessType('party_ledger', $hiddenParties).' as shown_party', $hiddenParties)
            ->selectRaw($this->unlessType('tally_stock_lines.amount', $hiddenAmounts).' as shown_amount', $hiddenAmounts)
            ->orderBy(self::SORTS[$filters['sort'] ?? 'date'], $filters['direction'] ?? 'desc')
            ->orderByDesc('tally_stock_lines.voucher_date')
            ->orderByDesc('tally_stock_lines.id')
            ->limit(self::MAX_ROWS)
            ->get();
        $products = $this->products->byItemName($company, $rows->pluck('stock_item')->unique()->values()->all());

        return response()->json([
            'totals' => [
                'in' => round((float) $totals->qty_in, 3),
                'out' => round((float) $totals->qty_out, 3),
                'vouchers' => (int) $totals->vouchers,
            ],
            'rows' => $rows->map(fn (object $row): array => [
                'id' => $row->id,
                'date' => Carbon::parse($row->voucher_date)->toDateString(),
                'voucher_type' => $row->voucher_type,
                'number' => $row->voucher_number,
                'product_id' => $products->get($row->stock_item)?->id,
                'product' => $products->get($row->stock_item)?->name ?? $row->stock_item,
                'party' => $row->shown_party,
                'godown' => $row->godown,
                'unit' => $row->unit,
                'in' => round((float) $row->qty_in, 3),
                'out' => round((float) $row->qty_out, 3),
                'counted' => $row->is_physical_count ? round((float) $row->qty, 3) : null,
                'amount' => $row->shown_amount === null ? null : round((float) $row->shown_amount, 2),
            ]),
            'rows_total' => (int) $totals->line_count,
        ]);
    }

    private function itemName(string $company, int $productId): ?string
    {
        $guid = Product::query()->whereKey($productId)->value('tally_guid');

        return $guid === null ? null : TallyMaster::query()
            ->where('company_name', $company)
            ->where('entity', 'stock_item')
            ->where('guid', $guid)
            ->value('name');
    }

    private function seesSuppliers(User $user): bool
    {
        return $user->can('reports.bills-payable') || $user->can('reports.suppliers');
    }

    /**
     * The column, or null on lines of the given types.
     *
     * @param  list<string>  $types
     */
    private function unlessType(string $column, array $types): string
    {
        return $types === [] ? $column : 'case when base_type in ('.implode(',', array_fill(0, count($types), '?')).") then null else $column end";
    }
}
