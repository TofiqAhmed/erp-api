<?php

namespace App\Modules\Reporting\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Procurement\Models\PurchaseOrder;
use App\Modules\Procurement\Models\PurchaseOrderPayment;
use App\Modules\Procurement\Services\PurchaseOrderPaymentSchedule;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class PaymentReportController extends Controller
{
    public function __construct(private readonly PurchaseOrderPaymentSchedule $schedule) {}

    /**
     * Only approved orders are payable; drafts, rejected and cancelled ones
     * never owe the supplier anything.
     */
    private const PAYABLE_STATUSES = ['APPROVED', 'SHIPPED', 'PARTIALLY_SHIPPED', 'COMPLETED'];

    private const URGENCIES = ['OVERDUE', 'DUE_SOON', 'UPCOMING', 'NO_DUE_DATE'];

    private const DEFAULT_URGENT_DAYS = 7;

    /**
     * What is still owed to suppliers, how urgent it is and to whom.
     *
     * An order's due date is the earliest payment due date among its
     * shipments; failing that, the earliest shipment B/L date plus the
     * order's credit days. An order with neither has no due date yet.
     * Amounts are shown in the order's own currency, with a SAR equivalent
     * (at the order's rate) so different currencies can be added up.
     *
     * PurchaseOrder carries HasOrgScope, so every row is already limited to
     * the user's accessible branches.
     */
    public function __invoke(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('reports.payments'), 403);

        $filters = $request->validate([
            'urgency' => ['nullable', 'string', 'in:'.implode(',', self::URGENCIES).',URGENT'],
            'supplier_id' => ['nullable', 'integer'],
            'branch_id' => ['nullable', 'integer'],
            'urgent_days' => ['nullable', 'integer', 'min:1', 'max:90'],
            'summary_only' => ['nullable', 'boolean'],
        ]);

        $urgentDays = (int) ($filters['urgent_days'] ?? self::DEFAULT_URGENT_DAYS);
        $today = today();

        $rows = PurchaseOrder::query()
            ->whereIn('status', self::PAYABLE_STATUSES)
            ->when($filters['supplier_id'] ?? null, fn ($q, $id) => $q->where('supplier_id', $id))
            ->when($filters['branch_id'] ?? null, fn ($q, $id) => $q->where('branch_id', $id))
            ->with(['supplier:id,name,code', 'branch:id,name,code', 'currency:id,code,symbol', 'payments', 'shipmentItems.shipment'])
            ->get()
            ->map(fn (PurchaseOrder $order) => $this->orderRow($order, $today, $urgentDays))
            ->filter(fn (array $row) => $row['balance'] > 0)
            ->values();

        $summary = $this->summary($rows, $urgentDays);

        if ($filters['summary_only'] ?? false) {
            return response()->json(['summary' => $summary, 'orders' => [], 'suppliers' => []]);
        }

        $urgency = $filters['urgency'] ?? null;

        if ($urgency !== null) {
            $rows = $rows->filter(fn (array $row) => $urgency === 'URGENT'
                ? in_array($row['urgency'], ['OVERDUE', 'DUE_SOON'], true)
                : $row['urgency'] === $urgency)->values();
        }

        return response()->json([
            'summary' => $summary,
            'orders' => $rows->sort(fn (array $a, array $b) => [$a['urgency_rank'], $a['due_date'] ?? '9999-12-31'] <=> [$b['urgency_rank'], $b['due_date'] ?? '9999-12-31'])
                ->map(fn (array $row) => collect($row)->except('urgency_rank')->all())
                ->values(),
            'suppliers' => $this->supplierRows($rows),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function orderRow(PurchaseOrder $order, Carbon $today, int $urgentDays): array
    {
        $paid = (float) $order->payments->sum('amount');
        $balance = round(max(0, (float) $order->pi_amount - $paid), 2);
        $due = $this->schedule->dueDate($order);
        $daysToDue = $due === null ? null : (int) $today->diffInDays($due, false);

        $urgency = match (true) {
            $due === null => 'NO_DUE_DATE',
            $daysToDue < 0 => 'OVERDUE',
            $daysToDue <= $urgentDays => 'DUE_SOON',
            default => 'UPCOMING',
        };

        return [
            'id' => $order->id,
            'po_number' => $order->po_number,
            'status' => $order->status,
            'supplier' => $order->supplier?->only(['id', 'name', 'code']),
            'branch' => $order->branch?->only(['id', 'name', 'code']),
            'currency' => $order->currency?->only(['id', 'code', 'symbol']),
            'payment_type' => $order->payment_type,
            'payment_days' => $order->payment_days,
            'pi_amount' => (float) $order->pi_amount,
            'paid' => round($paid, 2),
            'balance' => $balance,
            'balance_sar' => round($balance * (float) $order->exchange_rate_to_sar, 2),
            'payments_count' => $order->payments->count(),
            'payments' => $order->payments->sortBy('payment_date')->map(fn (PurchaseOrderPayment $payment): array => [
                'id' => $payment->id,
                'date' => $payment->payment_date?->toDateString(),
                'amount' => (float) $payment->amount,
                'reason' => $payment->reason,
                'reference' => $payment->reference,
            ])->values()->all(),
            'last_payment_date' => $order->payments->max('payment_date')?->toDateString(),
            'due_date' => $due?->toDateString(),
            'days_to_due' => $daysToDue,
            'urgency' => $urgency,
            'urgency_rank' => array_search($urgency, self::URGENCIES, true),
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function summary(Collection $rows, int $urgentDays): array
    {
        $bucket = fn (string $urgency) => [
            'count' => $rows->where('urgency', $urgency)->count(),
            'amount_sar' => round((float) $rows->where('urgency', $urgency)->sum('balance_sar'), 2),
        ];

        $urgent = $rows->whereIn('urgency', ['OVERDUE', 'DUE_SOON']);

        return [
            'urgent_days' => $urgentDays,
            'payments_pending' => $rows->count(),
            'outstanding_sar' => round((float) $rows->sum('balance_sar'), 2),
            'suppliers_to_pay' => $rows->pluck('supplier.id')->unique()->count(),
            'overdue' => $bucket('OVERDUE'),
            'due_soon' => $bucket('DUE_SOON'),
            'upcoming' => $bucket('UPCOMING'),
            'no_due_date' => $bucket('NO_DUE_DATE'),
            'urgent' => [
                'count' => $urgent->count(),
                'amount_sar' => round((float) $urgent->sum('balance_sar'), 2),
            ],
            'partly_paid' => $rows->where('paid', '>', 0)->count(),
        ];
    }

    /**
     * One row per supplier: what is owed, what is urgent and what is next due.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function supplierRows(Collection $rows): array
    {
        return $rows
            ->groupBy(fn (array $row) => $row['supplier']['id'] ?? 0)
            ->map(function (Collection $orders): array {
                $urgent = $orders->whereIn('urgency', ['OVERDUE', 'DUE_SOON']);

                return [
                    'supplier' => $orders->first()['supplier'],
                    'orders_count' => $orders->count(),
                    'outstanding_sar' => round((float) $orders->sum('balance_sar'), 2),
                    'overdue_sar' => round((float) $orders->where('urgency', 'OVERDUE')->sum('balance_sar'), 2),
                    'urgent_sar' => round((float) $urgent->sum('balance_sar'), 2),
                    'urgent_count' => $urgent->count(),
                    'next_due_date' => $orders->pluck('due_date')->filter()->sort()->first(),
                    'worst_urgency' => self::URGENCIES[$orders->min('urgency_rank')],
                ];
            })
            ->sortBy([['urgent_sar', 'desc'], ['outstanding_sar', 'desc']])
            ->values()
            ->all();
    }
}
