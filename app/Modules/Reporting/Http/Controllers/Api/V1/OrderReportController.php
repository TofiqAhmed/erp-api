<?php

namespace App\Modules\Reporting\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\ImportExport\Models\Container;
use App\Modules\ImportExport\Models\Shipment;
use App\Modules\Procurement\Models\Product;
use App\Modules\Procurement\Models\PurchaseOrder;
use App\Modules\Procurement\Models\PurchaseOrderItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class OrderReportController extends Controller
{
    private const PO_STATUSES = [
        'DRAFT', 'PENDING_APPROVAL', 'APPROVED', 'REJECTED',
        'SHIPPED', 'PARTIALLY_SHIPPED', 'COMPLETED', 'CANCELLED',
    ];

    private const CONTAINER_STATUSES = ['PENDING', 'PARTIAL', 'COMPLETE', 'EXCESS'];

    /**
     * Statuses where the order is live in the shipping pipeline, so containers
     * ordered but not yet booked on a shipment still count as outstanding.
     */
    private const OPEN_STATUSES = ['APPROVED', 'SHIPPED', 'PARTIALLY_SHIPPED'];

    /**
     * Order-to-receipt report. The chain is: purchase order (container_count
     * ordered) -> shipment items booked against its lines -> shipments ->
     * containers (declared vs offloaded). A container is attributed to every
     * order its shipment carries items for; the summary de-duplicates
     * containers so a shared shipment is never counted twice.
     *
     * PurchaseOrder/Shipment carry HasOrgScope, so every row is already
     * limited to the user's accessible branches.
     */
    public function __invoke(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('reports.orders'), 403);

        $filters = $request->validate([
            'status' => ['nullable', 'array'],
            'status.*' => ['string', 'in:'.implode(',', self::PO_STATUSES)],
            'container_status' => ['nullable', 'string', 'in:'.implode(',', self::CONTAINER_STATUSES)],
            'supplier_id' => ['nullable', 'integer'],
            'branch_id' => ['nullable', 'integer'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'summary_only' => ['nullable', 'boolean'],
        ]);

        $orders = PurchaseOrder::query()
            ->with(['supplier:id,name', 'branch:id,name,code', 'items:id,purchase_order_id,product_id,description,uom_id,qty', 'shipmentItems.shipment.containers'])
            ->when($filters['status'] ?? null, fn ($q, $statuses) => $q->whereIn('status', $statuses))
            ->when($filters['supplier_id'] ?? null, fn ($q, $id) => $q->where('supplier_id', $id))
            ->when($filters['branch_id'] ?? null, fn ($q, $id) => $q->where('branch_id', $id))
            ->when($filters['from'] ?? null, fn ($q, $date) => $q->whereDate('order_date', '>=', $date))
            ->when($filters['to'] ?? null, fn ($q, $date) => $q->whereDate('order_date', '<=', $date))
            ->orderByDesc('order_date')
            ->orderByDesc('id')
            ->get();

        $containerStatus = $filters['container_status'] ?? null;
        $summaryOnly = (bool) ($filters['summary_only'] ?? false);

        if ($containerStatus !== null) {
            $orders = $orders
                ->filter(fn (PurchaseOrder $order) => $this->orderContainers($order)->where('status', $containerStatus)->isNotEmpty())
                ->values();
        }

        if (! $summaryOnly) {
            $orders->loadMissing(['items.product:id,name,part_no', 'items.uom:id,code']);
        }

        $containers = $this->uniqueContainers($orders);
        $shipments = $orders
            ->flatMap(fn (PurchaseOrder $order) => $this->orderShipments($order))
            ->unique('id');

        return response()->json([
            'summary' => $this->summary($orders, $containers, $shipments),
            'orders' => $summaryOnly ? [] : $orders->map(fn (PurchaseOrder $order) => $this->orderRow($order))->values(),
            'containers' => $summaryOnly ? [] : $this->containerRows($orders, $containers, $containerStatus),
            'shipments' => $summaryOnly ? [] : $this->shipmentRows($orders, $shipments),
        ]);
    }

    /**
     * @return Collection<int, Shipment>
     */
    private function orderShipments(PurchaseOrder $order): Collection
    {
        return $order->shipmentItems->pluck('shipment')->filter()->unique('id')->values();
    }

    /**
     * @return Collection<int, Container>
     */
    private function orderContainers(PurchaseOrder $order): Collection
    {
        return $this->orderShipments($order)
            ->flatMap(fn (Shipment $shipment) => $shipment->containers)
            ->unique('id')
            ->values();
    }

    /**
     * @return array<string, mixed>
     */
    private function orderRow(PurchaseOrder $order): array
    {
        $shipments = $this->orderShipments($order);
        $containers = $this->orderContainers($order);

        $byStatus = collect(self::CONTAINER_STATUSES)
            ->mapWithKeys(fn (string $status) => [$status => $containers->where('status', $status)->count()])
            ->all();

        $orderedContainers = $order->container_count;
        $orderedQty = (float) $order->items->sum('qty');
        $shippedQty = (float) $order->shipmentItems->sum('qty');
        $shippedByItem = $order->shipmentItems->groupBy('purchase_order_item_id');

        return [
            'id' => $order->id,
            'po_number' => $order->po_number,
            'order_ref' => $order->order_ref,
            'status' => $order->status,
            'order_date' => $order->order_date?->toDateString(),
            'supplier' => $order->supplier?->name,
            'branch' => $order->branch?->name,
            'shipments_count' => $shipments->count(),
            'next_eta' => $shipments->where('status', '!=', 'COMPLETE')->pluck('eta_date')->filter()->sort()->first()?->toDateString(),
            'qty' => [
                'ordered' => $orderedQty,
                'shipped' => $shippedQty,
                'balance' => max(0, $orderedQty - $shippedQty),
            ],
            'containers' => [
                'ordered' => $orderedContainers,
                'booked' => $containers->count(),
                // null when the order never recorded a container count.
                'not_yet_booked' => $orderedContainers === null ? null : max(0, $orderedContainers - $containers->count()),
                'by_status' => $byStatus,
                'declared_qty' => (float) $containers->sum('qty_declared'),
                'offloaded_qty' => (float) $containers->sum('qty_offloaded'),
            ],
            'items' => $order->items->map(function (PurchaseOrderItem $item) use ($shippedByItem): array {
                $ordered = (float) $item->qty;
                $shipped = (float) ($shippedByItem->get($item->id)?->sum('qty') ?? 0);

                return [
                    'id' => $item->id,
                    'product' => $item->product->name ?? $item->description,
                    'origin' => Product::originOf($item->product?->part_no),
                    'unit' => $item->uom?->code,
                    'ordered' => $ordered,
                    'shipped' => $shipped,
                    'balance' => max(0, $ordered - $shipped),
                ];
            })->values()->all(),
        ];
    }

    /**
     * @param  Collection<int, PurchaseOrder>  $orders
     * @return Collection<int, Container>
     */
    private function uniqueContainers(Collection $orders): Collection
    {
        return $orders
            ->flatMap(fn (PurchaseOrder $order) => $this->orderShipments($order))
            ->unique('id')
            ->flatMap(fn (Shipment $shipment) => $shipment->containers)
            ->unique('id')
            ->values();
    }

    /**
     * @param  Collection<int, PurchaseOrder>  $orders
     * @param  Collection<int, Container>  $containers
     * @param  Collection<int, Shipment>  $shipments
     * @return array<string, mixed>
     */
    private function summary(Collection $orders, Collection $containers, Collection $shipments): array
    {
        $byStatus = collect(self::PO_STATUSES)
            ->mapWithKeys(fn (string $status) => [$status => $orders->where('status', $status)->count()])
            ->all();

        $notYetBooked = (int) $orders->sum(function (PurchaseOrder $order) {
            if ($order->container_count === null || ! in_array($order->status, self::OPEN_STATUSES, true)) {
                return 0;
            }

            return max(0, $order->container_count - $this->orderContainers($order)->count());
        });

        return [
            'orders' => [
                'total' => $orders->count(),
                'by_status' => $byStatus,
                // Approved, but nothing booked on a shipment yet.
                'awaiting_shipment' => $byStatus['APPROVED'],
                'shipped' => $byStatus['SHIPPED'],
                'partially_shipped' => $byStatus['PARTIALLY_SHIPPED'],
                'completed' => $byStatus['COMPLETED'],
            ],
            'containers' => [
                'ordered' => (int) $orders->sum('container_count'),
                'booked' => $containers->count(),
                'not_yet_booked' => $notYetBooked,
                'pending' => $containers->where('status', 'PENDING')->count(),
                'partial' => $containers->where('status', 'PARTIAL')->count(),
                'complete' => $containers->where('status', 'COMPLETE')->count(),
                'excess' => $containers->where('status', 'EXCESS')->count(),
                'declared_qty' => (float) $containers->sum('qty_declared'),
                'offloaded_qty' => (float) $containers->sum('qty_offloaded'),
            ],
            'shipments' => [
                'total' => $shipments->count(),
                'pending' => $shipments->where('status', 'PENDING')->count(),
                'partially_unloaded' => $shipments->where('status', 'PARTIALLY_UNLOADED')->count(),
                'complete' => $shipments->where('status', 'COMPLETE')->count(),
                'overdue' => $shipments->filter(fn (Shipment $shipment) => $this->isOverdue($shipment))->count(),
            ],
        ];
    }

    /**
     * @param  list<PurchaseOrder>  $orders
     * @return list<array{id: int, po_number: string}>
     */
    private function orderNames(array $orders): array
    {
        return array_map(fn (PurchaseOrder $order): array => ['id' => $order->id, 'po_number' => $order->po_number], $orders);
    }

    private function isOverdue(Shipment $shipment): bool
    {
        return $shipment->status !== 'COMPLETE'
            && $shipment->eta_date !== null
            && $shipment->eta_date->isBefore(today());
    }

    /**
     * @param  Collection<int, PurchaseOrder>  $orders
     * @param  Collection<int, Shipment>  $shipments
     * @return array<int, array<string, mixed>>
     */
    private function shipmentRows(Collection $orders, Collection $shipments): array
    {
        $ordersByShipment = [];

        foreach ($orders as $order) {
            foreach ($this->orderShipments($order) as $shipment) {
                $ordersByShipment[$shipment->id][] = $order;
            }
        }

        return $shipments
            ->map(fn (Shipment $shipment): array => [
                'id' => $shipment->id,
                'bl_number' => $shipment->bl_number,
                'status' => $shipment->status,
                'eta_date' => $shipment->eta_date?->toDateString(),
                'is_overdue' => $this->isOverdue($shipment),
                'supplier' => $ordersByShipment[$shipment->id][0]->supplier?->name,
                'orders' => $this->orderNames($ordersByShipment[$shipment->id]),
                'containers' => $shipment->containers->count(),
                'offloaded' => $shipment->containers->whereIn('status', ['COMPLETE', 'EXCESS'])->count(),
            ])
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, PurchaseOrder>  $orders
     * @param  Collection<int, Container>  $containers
     * @return array<int, array<string, mixed>>
     */
    private function containerRows(Collection $orders, Collection $containers, ?string $containerStatus): array
    {
        $poNumbersByShipment = [];
        $ordersByShipment = [];
        $supplierByShipment = [];
        $shipmentById = [];

        foreach ($orders as $order) {
            foreach ($this->orderShipments($order) as $shipment) {
                $poNumbersByShipment[$shipment->id][] = $order->po_number;
                $ordersByShipment[$shipment->id][] = $order;
                $supplierByShipment[$shipment->id] = $order->supplier?->name;
                $shipmentById[$shipment->id] = $shipment;
            }
        }

        return $containers
            ->when($containerStatus, fn (Collection $rows) => $rows->where('status', $containerStatus))
            ->map(function (Container $container) use ($poNumbersByShipment, $ordersByShipment, $supplierByShipment, $shipmentById) {
                $shipment = $shipmentById[$container->shipment_id];

                return [
                    'id' => $container->id,
                    'container_number' => $container->container_number,
                    'status' => $container->status,
                    'declared_qty' => (float) $container->qty_declared,
                    'offloaded_qty' => (float) $container->qty_offloaded,
                    'balance' => (float) $container->balance,
                    'unloaded_at' => $container->unloaded_at?->toDateTimeString(),
                    'remarks' => $container->remarks,
                    'shipment_id' => $shipment->id,
                    'bl_number' => $shipment->bl_number,
                    'shipment_status' => $shipment->status,
                    'eta_date' => $shipment->eta_date?->toDateString(),
                    'is_overdue' => $this->isOverdue($shipment),
                    'supplier' => $supplierByShipment[$shipment->id] ?? null,
                    'po_numbers' => array_values(array_unique($poNumbersByShipment[$shipment->id] ?? [])),
                    'orders' => $this->orderNames($ordersByShipment[$shipment->id] ?? []),
                ];
            })
            ->values()
            ->all();
    }
}
