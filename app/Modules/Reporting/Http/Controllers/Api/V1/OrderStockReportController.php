<?php

namespace App\Modules\Reporting\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\ImportExport\Models\Container;
use App\Modules\ImportExport\Models\ContainerItem;
use App\Modules\ImportExport\Models\Shipment;
use App\Modules\ImportExport\Models\ShipmentItem;
use App\Modules\Inventory\Services\TallyProductLookup;
use App\Modules\Inventory\Services\TallyStockBalanceService;
use App\Modules\Procurement\Models\Product;
use App\Modules\Procurement\Models\PurchaseOrder;
use App\Modules\Procurement\Models\PurchaseOrderItem;
use App\Modules\TallySync\Services\TallyCompanyContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Every product with the stock in hand in Tally, what is still to come on
 * purchase orders, and what the two make together.
 *
 * Still to come is what an approved order has not yet offloaded, shipped or
 * not. Only orders of the company whose books Tally holds count: the stock is
 * that company's.
 *
 * With the inventory report's permission each figure also has its value in
 * SAR: the stock as that report values it, and what is to come at the direct
 * cost of its order, which has the freight and other charges in it too.
 */
class OrderStockReportController extends Controller
{
    /** Approved, and not received in full. */
    private const OPEN_STATUSES = ['APPROVED', 'SHIPPED', 'PARTIALLY_SHIPPED'];

    public function __construct(
        private readonly TallyCompanyContext $context,
        private readonly TallyStockBalanceService $balances,
        private readonly TallyProductLookup $products,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('reports.orders'), 403);

        $company = $this->context->tallyCompany();
        if ($company === null || ! $this->context->canSee($request->user())) {
            return response()->json(['as_of' => today()->toDateString(), 'products' => []]);
        }

        $coming = $this->coming();
        $balances = $this->balances->balances($company, today()->toDateString());
        $values = $request->user()->can('reports.inventory')
            ? $this->balances->stockValues($company, today()->toDateString(), $balances)
            : null;
        $byItem = $this->products->byItemName($company, null, ['category:id,name']);

        $rows = $byItem
            ->filter(fn (Product $product, string $item): bool => $product->is_active || $coming->has($product->id) || ($balances[$item]['closing'] ?? 0) != 0)
            ->map(fn (Product $product, string $item): array => $this->row(
                $product,
                (float) ($balances[$item]['closing'] ?? 0),
                $balances[$item]['unit'] ?? $product->unit,
                $coming->get($product->id, collect()),
                $values === null ? null : (float) ($values[$item] ?? 0),
            ))
            ->values();

        // Ordered, but no longer an item in Tally: there is none in hand.
        $gone = Product::query()->with('category:id,name')->findMany($coming->keys()->diff($byItem->pluck('id')))
            ->map(fn (Product $product): array => $this->row($product, 0.0, $product->unit, $coming->get($product->id), $values === null ? null : 0.0));

        return response()->json([
            'as_of' => today()->toDateString(),
            'products' => $rows->concat($gone)
                ->sortBy(fn (array $row): array => [$row['orders'] === [] ? 1 : 0, $row['name']])
                ->values(),
        ]);
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $orders
     * @param  float|null  $value  Of the stock in hand; null for a user who may not see values
     * @return array<string, mixed>
     */
    private function row(Product $product, float $onHand, ?string $unit, Collection $orders, ?float $value): array
    {
        $coming = (float) $orders->sum('coming');
        $comingValue = (float) $orders->sum('coming_value');
        // Kilos cannot be added to bags.
        $sameUnit = $orders->every(fn (array $order): bool => $this->sameUnit($order['unit'], $unit));

        return [
            'id' => $product->id,
            'name' => $product->name,
            'part_no' => $product->part_no,
            'origin' => Product::originOf($product->part_no),
            'category' => $product->category?->name,
            'unit' => $unit,
            'on_hand' => round($onHand, 3),
            // Null when an order is in another unit than the stock.
            'coming' => $sameUnit ? round($coming, 3) : null,
            'total' => $sameUnit ? round($onHand + $coming, 3) : null,
            'next_eta' => $orders->pluck('next_eta')->filter()->min(),
            'stock_value' => $value === null ? null : round($value, 2),
            'coming_value' => $value === null ? null : round($comingValue, 2),
            'total_value' => $value === null ? null : round($value + $comingValue, 2),
            'orders' => $orders->map(fn (array $order): array => $value === null ? [...$order, 'coming_value' => null] : $order)->values()->all(),
        ];
    }

    /**
     * The open order lines with something still to come, by product.
     *
     * @return Collection<int, Collection<int, array<string, mixed>>>
     */
    private function coming(): Collection
    {
        return PurchaseOrder::query()
            ->where('company_id', $this->context->erpCompanyId())
            ->whereIn('status', self::OPEN_STATUSES)
            ->with(['supplier:id,name', 'items.uom:id,code', 'items.packings', 'shipmentItems.shipment.containers.items'])
            ->orderBy('order_date')
            ->orderBy('id')
            ->get()
            ->flatMap(function (PurchaseOrder $order): Collection {
                $shipments = $order->shipmentItems->groupBy('purchase_order_item_id');

                return $order->items->map(function (PurchaseOrderItem $item) use ($order, $shipments): array {
                    $booked = $shipments->get($item->id, collect());
                    $received = (float) $booked->groupBy('shipment_id')
                        ->sum(fn (Collection $lines): float => $this->received($lines->first()->shipment, $item->id, (float) $lines->sum('qty')));

                    $coming = round(max(0, (float) $item->qty - $received), 3);

                    return [
                        'item_id' => $item->id,
                        'product_id' => $item->product_id,
                        'id' => $order->id,
                        'po_number' => $order->po_number,
                        'status' => $order->status,
                        'payment_type' => $order->payment_type,
                        'order_date' => $order->order_date?->toDateString(),
                        'supplier' => $order->supplier?->name,
                        'unit' => $item->uom?->code,
                        'ordered' => (float) $item->qty,
                        'ordered_mt' => $this->tonnes($item),
                        'shipped' => (float) $booked->sum('qty'),
                        'received' => round($received, 3),
                        'coming' => $coming,
                        'containers' => $this->containers($order, $item, $booked),
                        'coming_value' => round($coming * $this->unitCost($order, $item), 2),
                        'next_eta' => $booked->pluck('shipment')->where('status', '!=', 'COMPLETE')->pluck('eta_date')->filter()->min()?->toDateString(),
                    ];
                });
            })
            ->filter(fn (array $line): bool => $line['coming'] > 0)
            ->groupBy('product_id');
    }

    /**
     * How much of an order line was offloaded from a shipment. Containers
     * booked before their contents were recorded only know their total: the
     * line then has the part of what it shipped that they were offloaded to.
     */
    private function received(Shipment $shipment, int $itemId, float $shipped): float
    {
        $contents = $shipment->containers->flatMap->items;
        if ($contents->isNotEmpty()) {
            return (float) $contents->where('purchase_order_item_id', $itemId)->sum('qty_offloaded');
        }

        $declared = (float) $shipment->containers->sum('qty_declared');

        return $declared > 0 ? $shipped * min(1, (float) $shipment->containers->sum('qty_offloaded') / $declared) : 0.0;
    }

    /**
     * The containers an order line is still to come in. An order's count is not
     * divided among its products: `shared` tells that others come in them too.
     *
     * @param  Collection<int, ShipmentItem>  $booked  What was shipped of the line
     * @return array{booked: list<int>, not_booked: int|null, shared: bool} `booked` by id; `not_booked` null when the order has no count
     */
    private function containers(PurchaseOrder $order, PurchaseOrderItem $item, Collection $booked): array
    {
        $shared = false;
        $waiting = [];

        foreach ($booked->pluck('shipment')->unique('id') as $shipment) {
            $itemised = $shipment->containers->contains(fn (Container $container): bool => $container->items->isNotEmpty());

            foreach ($shipment->containers as $container) {
                $holds = $itemised
                    ? $container->items->contains(fn (ContainerItem $content): bool => $content->purchase_order_item_id === $item->id && $content->qty_offloaded < $content->qty)
                    : in_array($container->status, ['PENDING', 'PARTIAL'], true);
                if ($holds) {
                    $waiting[] = $container->id;
                    $shared = $shared || ($itemised
                        ? $container->items->contains('product_id', '!=', $item->product_id)
                        : $order->shipmentItems->where('shipment_id', $shipment->id)->contains('product_id', '!=', $item->product_id));
                }
            }
        }

        $toShip = fn (PurchaseOrderItem $line): bool => (float) $line->qty > (float) $order->shipmentItems->where('purchase_order_item_id', $line->id)->sum('qty');
        $notBooked = match (true) {
            ! $toShip($item) => 0,
            $order->container_count === null => null,
            default => max(0, $order->container_count - $order->shipmentItems->pluck('shipment')->unique('id')->sum(fn (Shipment $shipment): int => $shipment->containers->count())),
        };

        return [
            'booked' => $waiting,
            'not_booked' => $notBooked,
            'shared' => $shared || ($notBooked > 0 && $order->items->contains(fn (PurchaseOrderItem $other): bool => $other->product_id !== $item->product_id && $toShip($other))),
        ];
    }

    /**
     * What was ordered in metric tons: as typed on an order in MT, else by the
     * weight of its bags or cartons. Null when neither tells it.
     */
    private function tonnes(PurchaseOrderItem $item): ?float
    {
        $inTonnes = $item->price_basis === 'PER_MT';
        if ($inTonnes && $item->order_qty !== null) {
            return (float) $item->order_qty;
        }

        $packing = $item->packings->first();
        if ($packing === null || $packing->pack_weight_unit !== 'KG' || (float) $packing->pack_weight_value <= 0) {
            return null;
        }

        $packs = (float) ($inTonnes ? $item->qty : $item->order_qty ?? $item->qty);

        return round($packs * (float) $packing->pack_weight_value / 1000, 3);
    }

    /** In SAR. An order without a direct cost is taken at its price. */
    private function unitCost(PurchaseOrder $order, PurchaseOrderItem $item): float
    {
        if ($item->direct_cost !== null) {
            return (float) $item->direct_cost;
        }

        return (float) $item->qty > 0 ? (float) $item->line_amount * (float) ($order->exchange_rate_to_sar ?? 1) / (float) $item->qty : 0.0;
    }

    /** "Ctn" and "Ctn of 48 Pcs" count the same thing, as do "Bag" and "BAGS". */
    private function sameUnit(?string $one, ?string $other): bool
    {
        $key = fn (?string $unit): string => rtrim(strtolower(strtok(trim((string) $unit), ' ') ?: ''), 's');

        return $key($one) === $key($other);
    }
}
