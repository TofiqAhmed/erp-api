<?php

namespace App\Modules\Reporting\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Inventory\Services\TallyProductLookup;
use App\Modules\Inventory\Services\TallyStockBalanceService;
use App\Modules\Reporting\Services\SalesReportBills;
use App\Modules\TallySync\Models\TallySale;
use App\Modules\TallySync\Models\TallyVoucher;
use App\Modules\TallySync\Services\TallyCompanyContext;
use App\Modules\TallySync\Services\TallyCustomerGroups;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * The items of each bill sold for less than they had cost, often a price typed
 * wrong. What the bill gave of an item free counts as a discount on the rest of
 * it. Both are before VAT; the cost has customs and freight in it.
 */
class SalesBelowCostController extends Controller
{
    /** Less than a halala is rounding. */
    private const ROUNDING = 0.01;

    public function __construct(
        private readonly TallyCompanyContext $context,
        private readonly TallyCustomerGroups $groups,
        private readonly TallyStockBalanceService $stock,
        private readonly TallyProductLookup $products,
        private readonly SalesReportBills $bills,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        // It shows what goods cost, so the sales report alone does not open it.
        abort_unless($request->user()->can('reports.sales') && $request->user()->can('reports.below-cost'), 403);

        $filters = $request->validate([
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after_or_equal:from'],
            ...SalesReportBills::RULES,
        ]);
        $company = $this->context->tallyCompany();

        // Users of another company, and every user before Tally first reports, see nothing.
        if ($company === null || ! $this->context->canSee($request->user())) {
            return response()->json(['lines' => [], 'without_cost' => 0]);
        }

        $from = Carbon::parse($filters['from'])->toDateString();
        $to = Carbon::parse($filters['to'])->toDateString();
        ['below' => $costs, 'unknown' => $unknown] = $this->stock->soldBelowCost($company, $from, $to, self::ROUNDING);
        $lines = fn (Collection $ids): Builder => $this->bills->query($company, $from, $to, $filters)
            ->where('tally_sales.kind', TallySale::KIND_SALE)
            ->join('tally_stock_lines', 'tally_stock_lines.tally_voucher_id', '=', 'tally_sales.tally_voucher_id')
            ->whereIn('tally_stock_lines.id', $ids);
        $below = collect($costs)->keys()->chunk(1000)->flatMap(fn (Collection $ids): Collection => $lines($ids)
            ->toBase()
            ->get([
                'tally_stock_lines.id', 'tally_stock_lines.stock_item', 'tally_stock_lines.unit',
                'tally_sales.tally_voucher_id', 'tally_sales.voucher_date', 'tally_sales.voucher_number', 'tally_sales.party', 'tally_sales.party_ledger',
            ]));

        $this->groups->load($company);
        $products = $this->products->byItemName($company, $below->pluck('stock_item')->unique()->values()->all());
        $writers = $this->writers($below->pluck('tally_voucher_id')->unique());

        return response()->json([
            'lines' => $below
                ->map(function (object $line) use ($costs, $products, $writers): array {
                    ['qty' => $qty, 'amount' => $amount, 'cost' => $cost, 'last_cost' => $lastCost] = $costs[$line->id];
                    $price = $amount / $qty;
                    $ledger = (string) $line->party_ledger;

                    return [
                        'id' => $line->id,
                        'stock_item' => $line->stock_item,
                        'name' => $products->get($line->stock_item)?->name ?? $line->stock_item,
                        'part_no' => $products->get($line->stock_item)?->part_no,
                        'unit' => $line->unit,
                        'voucher' => $line->tally_voucher_id,
                        'number' => $line->voucher_number,
                        'date' => substr((string) $line->voucher_date, 0, 10),
                        'customer' => $line->party,
                        // Cash bills are no salesman's.
                        'salesman' => $this->groups->isCustomer($ledger) ? $this->groups->holderOf($ledger) : null,
                        'written_by' => $writers[$line->tally_voucher_id] ?? null,
                        'qty' => round($qty, 4),
                        'price' => round($price, 2),
                        'cost' => round($cost, 2),
                        'last_cost' => $lastCost === null ? null : round($lastCost, 2),
                        'loss' => round($cost * $qty - $amount, 2),
                    ];
                })
                ->sortByDesc('loss')
                ->values(),
            'without_cost' => collect($unknown)->chunk(1000)->sum(fn (Collection $ids): int => $lines($ids)->count()),
        ]);
    }

    /**
     * Who entered each bill in Tally.
     *
     * @param  Collection<int, int>  $vouchers
     * @return array<int, string|null>
     */
    private function writers(Collection $vouchers): array
    {
        return $vouchers->chunk(1000)
            ->flatMap(fn (Collection $ids): Collection => TallyVoucher::query()->whereKey($ids)->toBase()->get(['id', 'payload->entered_by as entered_by']))
            ->pluck('entered_by', 'id')
            ->all();
    }
}
