<?php

namespace App\Modules\Reporting\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\ImportExport\Models\Container;
use App\Modules\ImportExport\Models\Shipment;
use App\Modules\Procurement\Models\PurchaseOrder;
use App\Modules\Procurement\Models\PurchaseOrderPayment;
use App\Modules\Procurement\Services\PurchaseOrderPaymentSchedule;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class SupplierReportController extends Controller
{
    /**
     * Orders actually placed with the supplier; drafts, rejected and
     * cancelled orders say nothing about how the supplier performs.
     */
    private const PLACED_STATUSES = ['APPROVED', 'SHIPPED', 'PARTIALLY_SHIPPED', 'COMPLETED'];

    private const OPEN_STATUSES = ['APPROVED', 'SHIPPED', 'PARTIALLY_SHIPPED'];

    private const FILTERS = ['open_orders', 'outstanding', 'overdue_payment', 'overdue_shipment', 'late_delivery'];

    public function __construct(private readonly PurchaseOrderPaymentSchedule $schedule) {}

    /**
     * One row per supplier we have placed orders with: what we bought, what we
     * owe, and how reliably it arrives. Amounts are in SAR, converted at each
     * order's own rate; each supplier also lists its orders in the order's
     * own currency.
     *
     * Delivery is judged on completed shipments: a shipment is on time when
     * its last container was offloaded on or before the ETA, and the lead time
     * runs from the order date to that last offload.
     *
     * PurchaseOrder carries HasOrgScope, so everything is already limited to
     * the user's accessible branches.
     */
    public function __invoke(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('reports.suppliers'), 403);

        $filters = $request->validate([
            'filter' => ['nullable', 'string', 'in:'.implode(',', self::FILTERS)],
            'supplier_id' => ['nullable', 'integer'],
            'branch_id' => ['nullable', 'integer'],
        ]);

        $today = today();

        $suppliers = PurchaseOrder::query()
            ->whereIn('status', self::PLACED_STATUSES)
            ->when($filters['supplier_id'] ?? null, fn ($q, $id) => $q->where('supplier_id', $id))
            ->when($filters['branch_id'] ?? null, fn ($q, $id) => $q->where('branch_id', $id))
            ->with([
                'supplier:id,name,code,country_id,country_name,payment_days,payment_terms,is_active', 'supplier.country:id,name,iso2',
                'payments',
                'shipmentItems.shipment.containers',
            ])
            ->get()
            ->groupBy('supplier_id')
            ->map(fn (Collection $orders) => $this->supplierRow($orders, $today))
            ->values();

        $summary = $this->summary($suppliers);

        if ($filters['filter'] ?? null) {
            $suppliers = $suppliers->filter(fn (array $row) => $this->matches($row, $filters['filter']))->values();
        }

        return response()->json([
            'summary' => $summary,
            'suppliers' => $suppliers
                ->sort(fn (array $a, array $b) => [$b['payments']['outstanding_sar'], $b['purchases']['value_sar']] <=> [$a['payments']['outstanding_sar'], $a['purchases']['value_sar']])
                ->values(),
        ]);
    }

    /**
     * What one supplier's row is made of: its orders, payments, shipments and
     * containers.
     */
    public function show(Request $request, int $supplier): JsonResponse
    {
        abort_unless($request->user()->can('reports.suppliers'), 403);

        $today = today();
        $orders = PurchaseOrder::query()
            ->whereIn('status', self::PLACED_STATUSES)
            ->where('supplier_id', $supplier)
            ->with(['currency:id,code', 'payments', 'shipmentItems.shipment.containers'])
            ->orderByDesc('order_date')
            ->orderByDesc('id')
            ->get();
        $orderedOn = $this->orderedOn($orders);
        $shipments = $orders->flatMap(fn (PurchaseOrder $order) => $order->shipmentItems->pluck('shipment')->filter())->unique('id')->values();
        $orderIds = [];

        foreach ($orders as $order) {
            foreach ($order->shipmentItems->pluck('shipment')->filter()->unique('id') as $shipment) {
                $orderIds[$shipment->id][] = $order->id;
            }
        }

        return response()->json([
            'orders' => $orders->map(fn (PurchaseOrder $order): array => [
                'id' => $order->id,
                'po_number' => $order->po_number,
                'status' => $order->status,
                'open' => in_array($order->status, self::OPEN_STATUSES, true),
                'order_date' => $order->order_date?->toDateString(),
                'due_date' => $this->schedule->dueDate($order)?->toDateString(),
                'value_sar' => round((float) $order->total_sar_amount, 2),
                ...$this->orderRow($order, $today),
            ])->values(),
            'payments' => $orders->flatMap(fn (PurchaseOrder $order) => $order->payments->map(fn (PurchaseOrderPayment $payment): array => [
                'id' => $payment->id,
                'date' => $payment->payment_date?->toDateString(),
                'order_id' => $order->id,
                'currency' => $order->currency?->code,
                'amount' => (float) $payment->amount,
                'amount_sar' => round((float) $payment->amount * (float) $order->exchange_rate_to_sar, 2),
                'reason' => $payment->reason,
                'reference' => $payment->reference,
            ]))->sortByDesc('date')->values(),
            'shipments' => $shipments->map(function (Shipment $shipment) use ($orderedOn, $orderIds, $today): array {
                $timing = $this->timing($shipment, $orderedOn);

                return [
                    'id' => $shipment->id,
                    'bl_number' => $shipment->bl_number,
                    'status' => $shipment->status,
                    'order_ids' => $orderIds[$shipment->id],
                    'eta_date' => $shipment->eta_date?->toDateString(),
                    'is_overdue' => $this->isOverdue($shipment, $today),
                    ...$timing,
                    'arrived' => $timing['arrived']?->toDateString(),
                    'containers' => $shipment->containers->count(),
                ];
            }),
            'containers' => $shipments->flatMap(fn (Shipment $shipment) => $shipment->containers->map(fn (Container $container): array => [
                'id' => $container->id,
                'container_number' => $container->container_number,
                'status' => $container->status,
                'bl_number' => $shipment->bl_number,
                'order_ids' => $orderIds[$shipment->id],
                'declared_qty' => (float) $container->qty_declared,
                'offloaded_qty' => (float) $container->qty_offloaded,
                'unloaded_at' => $container->unloaded_at?->toDateString(),
            ]))->values(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function matches(array $row, string $filter): bool
    {
        return match ($filter) {
            'open_orders' => $row['orders']['open'] > 0,
            'outstanding' => $row['payments']['outstanding_sar'] > 0,
            'overdue_payment' => $row['payments']['overdue_sar'] > 0,
            'overdue_shipment' => $row['shipments']['overdue'] > 0,
            'late_delivery' => $row['delivery']['late'] > 0,
            default => true,
        };
    }

    /**
     * @param  Collection<int, PurchaseOrder>  $orders
     * @return array<string, mixed>
     */
    private function supplierRow(Collection $orders, Carbon $today): array
    {
        $supplier = $orders->first()->supplier;

        $orderRows = $orders->map(fn (PurchaseOrder $order) => $this->orderRow($order, $today));

        $shipments = $orders
            ->flatMap(fn (PurchaseOrder $order) => $order->shipmentItems->pluck('shipment')->filter())
            ->unique('id');

        $containers = $shipments->flatMap(fn (Shipment $shipment) => $shipment->containers)->unique('id');

        return [
            'supplier' => [
                ...$supplier->only(['id', 'name', 'code', 'payment_days', 'payment_terms', 'is_active']),
                // Most supplier countries come from Tally with no ERP country row.
                'country' => $supplier->country?->only(['id', 'name', 'iso2']) ?? ($supplier->country_name !== null ? ['id' => null, 'name' => $supplier->country_name, 'iso2' => null] : null),
            ],
            'orders' => [
                'total' => $orders->count(),
                'open' => $orders->whereIn('status', self::OPEN_STATUSES)->count(),
                'completed' => $orders->where('status', 'COMPLETED')->count(),
            ],
            'purchases' => [
                'value_sar' => round((float) $orders->sum('total_sar_amount'), 2),
            ],
            'payments' => [
                'paid_sar' => round((float) $orderRows->sum('paid_sar'), 2),
                'outstanding_sar' => round((float) $orderRows->sum('balance_sar'), 2),
                'overdue_sar' => round((float) $orderRows->where('payment_overdue', true)->sum('balance_sar'), 2),
                'unpaid_orders' => $orderRows->where('balance', '>', 0)->count(),
            ],
            'shipments' => [
                'total' => $shipments->count(),
                'complete' => $shipments->where('status', 'COMPLETE')->count(),
                'in_progress' => $shipments->where('status', '!=', 'COMPLETE')->count(),
                'overdue' => $shipments->filter(fn (Shipment $shipment) => $this->isOverdue($shipment, $today))->count(),
            ],
            'containers' => [
                'total' => $containers->count(),
                'pending' => $containers->where('status', 'PENDING')->count(),
                'partial' => $containers->where('status', 'PARTIAL')->count(),
                'complete' => $containers->where('status', 'COMPLETE')->count(),
                'excess' => $containers->where('status', 'EXCESS')->count(),
            ],
            'delivery' => $this->delivery($shipments, $this->orderedOn($orders)),
        ];
    }

    /**
     * The earliest order date each shipment carries items for, to time its lead.
     *
     * @param  Collection<int, PurchaseOrder>  $orders
     * @return array<int, Carbon>
     */
    private function orderedOn(Collection $orders): array
    {
        $orderedOn = [];

        foreach ($orders as $order) {
            foreach ($order->shipmentItems->pluck('shipment')->filter()->unique('id') as $shipment) {
                $orderedOn[$shipment->id] = isset($orderedOn[$shipment->id])
                    ? $orderedOn[$shipment->id]->min($order->order_date)
                    : $order->order_date;
            }
        }

        return $orderedOn;
    }

    /**
     * When a completed shipment arrived, against its ETA and its order date.
     *
     * @param  array<int, Carbon>  $orderedOn
     * @return array{arrived: Carbon|null, delay_days: int|null, lead_days: int|null}
     */
    private function timing(Shipment $shipment, array $orderedOn): array
    {
        $arrived = $shipment->status === 'COMPLETE' ? $shipment->containers->pluck('unloaded_at')->filter()->max() : null;

        return [
            'arrived' => $arrived,
            'delay_days' => $arrived !== null && $shipment->eta_date !== null
                ? (int) $shipment->eta_date->startOfDay()->diffInDays($arrived->copy()->startOfDay(), false)
                : null,
            'lead_days' => $arrived !== null && isset($orderedOn[$shipment->id])
                ? (int) $orderedOn[$shipment->id]->startOfDay()->diffInDays($arrived->copy()->startOfDay(), false)
                : null,
        ];
    }

    /**
     * Timeliness of the supplier's completed shipments.
     *
     * @param  Collection<int, Shipment>  $shipments
     * @param  array<int, Carbon>  $orderedOn
     * @return array<string, mixed>
     */
    private function delivery(Collection $shipments, array $orderedOn): array
    {
        $completed = $shipments->where('status', 'COMPLETE')->map(fn (Shipment $shipment): array => $this->timing($shipment, $orderedOn));

        $timed = $completed->whereNotNull('delay_days');
        $onTime = $timed->where('delay_days', '<=', 0)->count();
        $leads = $completed->pluck('lead_days')->filter(fn ($days) => $days !== null);

        return [
            'completed_shipments' => $completed->count(),
            'on_time' => $onTime,
            'late' => $timed->count() - $onTime,
            'on_time_pct' => $timed->isEmpty() ? null : round($onTime / $timed->count() * 100, 1),
            'avg_delay_days' => $timed->isEmpty() ? null : round((float) $timed->avg('delay_days'), 1),
            'avg_lead_days' => $leads->isEmpty() ? null : round((float) $leads->avg(), 1),
        ];
    }

    private function isOverdue(Shipment $shipment, Carbon $today): bool
    {
        return $shipment->status !== 'COMPLETE'
            && $shipment->eta_date !== null
            && $shipment->eta_date->isBefore($today);
    }

    /**
     * Payment figures for one order, in SAR where marked.
     *
     * @return array{balance: float, paid_sar: float, balance_sar: float, payment_overdue: bool}
     */
    private function orderRow(PurchaseOrder $order, Carbon $today): array
    {
        $paid = (float) $order->payments->sum('amount');
        $balance = round(max(0, (float) $order->pi_amount - $paid), 2);
        $rate = (float) $order->exchange_rate_to_sar;
        $due = $balance > 0 ? $this->schedule->dueDate($order) : null;

        return [
            'balance' => $balance,
            'paid_sar' => round($paid * $rate, 2),
            'balance_sar' => round($balance * $rate, 2),
            'payment_overdue' => $due !== null && $due->isBefore($today),
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $suppliers
     * @return array<string, mixed>
     */
    private function summary(Collection $suppliers): array
    {
        $completed = $suppliers->sum(fn (array $row) => $row['delivery']['completed_shipments']);
        $onTime = $suppliers->sum(fn (array $row) => $row['delivery']['on_time']);
        $timed = $onTime + $suppliers->sum(fn (array $row) => $row['delivery']['late']);

        return [
            'suppliers' => $suppliers->count(),
            'orders' => $suppliers->sum(fn (array $row) => $row['orders']['total']),
            'purchases_sar' => round((float) $suppliers->sum(fn (array $row) => $row['purchases']['value_sar']), 2),
            'paid_sar' => round((float) $suppliers->sum(fn (array $row) => $row['payments']['paid_sar']), 2),
            'outstanding_sar' => round((float) $suppliers->sum(fn (array $row) => $row['payments']['outstanding_sar']), 2),
            'overdue_sar' => round((float) $suppliers->sum(fn (array $row) => $row['payments']['overdue_sar']), 2),
            'with_open_orders' => $suppliers->filter(fn (array $row) => $this->matches($row, 'open_orders'))->count(),
            'with_outstanding' => $suppliers->filter(fn (array $row) => $this->matches($row, 'outstanding'))->count(),
            'with_overdue_payment' => $suppliers->filter(fn (array $row) => $this->matches($row, 'overdue_payment'))->count(),
            'with_overdue_shipment' => $suppliers->filter(fn (array $row) => $this->matches($row, 'overdue_shipment'))->count(),
            'with_late_delivery' => $suppliers->filter(fn (array $row) => $this->matches($row, 'late_delivery'))->count(),
            'completed_shipments' => $completed,
            'on_time_pct' => $timed === 0 ? null : round($onTime / $timed * 100, 1),
        ];
    }
}
