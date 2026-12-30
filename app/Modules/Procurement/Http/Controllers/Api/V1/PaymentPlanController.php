<?php

namespace App\Modules\Procurement\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Procurement\Http\Requests\SavePaymentPlanRequest;
use App\Modules\Procurement\Models\PurchaseOrder;
use App\Modules\Procurement\Models\PurchaseOrderPaymentPlan;
use App\Modules\Procurement\Services\PurchaseOrderPaymentSchedule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Which supplier is to be paid when, beside the day agreed with them.
 */
class PaymentPlanController extends Controller
{
    private const ORDER_RELATIONS = ['supplier:id,name,code', 'branch:id,name', 'currency:id,code', 'payments', 'shipmentItems.shipment'];

    public function __construct(private readonly PurchaseOrderPaymentSchedule $schedule) {}

    /** The soonest first. */
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('purchase-orders.plan-payments'), 403);
        $filters = $request->validate(['purchase_order_id' => ['nullable', 'integer']]);

        $plans = PurchaseOrderPaymentPlan::query()
            // PurchaseOrder carries HasOrgScope: only the user's own branches.
            ->whereHas('purchaseOrder')
            ->when($filters['purchase_order_id'] ?? null, fn ($query, $id) => $query->where('purchase_order_id', $id))
            ->with(['createdBy:id,name', 'payment', 'purchaseOrder' => fn ($query) => $query->with(self::ORDER_RELATIONS)])
            ->orderBy('planned_date')
            ->orderBy('id')
            ->get();

        return response()->json(['data' => $plans->map($this->planRow(...))]);
    }

    /** Orders with something left to plan. */
    public function orders(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('purchase-orders.plan-payments'), 403);

        $orders = PurchaseOrder::query()
            ->whereIn('status', PurchaseOrder::PAYABLE_STATUSES)
            ->with([...self::ORDER_RELATIONS, 'paymentPlans'])
            ->latest('id')
            ->get()
            ->map(fn (PurchaseOrder $order): array => [...$this->orderRow($order), 'unplanned' => $order->unplannedBalance()])
            ->filter(fn (array $row): bool => $row['unplanned'] > 0)
            ->values();

        return response()->json(['data' => $orders]);
    }

    public function store(SavePaymentPlanRequest $request): JsonResponse
    {
        $plan = $request->order()->paymentPlans()->create([...$request->validated(), 'created_by' => $request->user()->id]);

        return response()->json(['data' => $this->planRow($this->loaded($plan))], 201);
    }

    public function update(SavePaymentPlanRequest $request, PurchaseOrderPaymentPlan $paymentPlan): JsonResponse
    {
        $this->abortIfPaid($paymentPlan);

        $paymentPlan->fill($request->validated());
        if ($paymentPlan->isDirty('planned_date')) {
            // A new day is reminded of afresh.
            $paymentPlan->fill(['reminded_day_before_at' => null, 'reminded_on_day_at' => null]);
        }
        $paymentPlan->save();

        return response()->json(['data' => $this->planRow($this->loaded($paymentPlan))]);
    }

    public function destroy(PurchaseOrderPaymentPlan $paymentPlan): JsonResponse
    {
        // Not found, rather than forbidden, outside the user's branches.
        $this->authorize('planPayments', PurchaseOrder::query()->findOrFail($paymentPlan->purchase_order_id));
        $this->abortIfPaid($paymentPlan);

        $paymentPlan->delete();

        return response()->json(status: 204);
    }

    private function abortIfPaid(PurchaseOrderPaymentPlan $plan): void
    {
        abort_if($plan->purchase_order_payment_id !== null, 422, 'This planned payment has been made and can no longer be changed.');
    }

    private function loaded(PurchaseOrderPaymentPlan $plan): PurchaseOrderPaymentPlan
    {
        return $plan->load(['createdBy:id,name', 'payment', 'purchaseOrder' => fn ($query) => $query->with(self::ORDER_RELATIONS)]);
    }

    /**
     * @return array<string, mixed>
     */
    private function planRow(PurchaseOrderPaymentPlan $plan): array
    {
        return [
            'id' => $plan->id,
            'amount' => (float) $plan->amount,
            'amount_sar' => round((float) $plan->amount * (float) $plan->purchaseOrder->exchange_rate_to_sar, 2),
            'planned_date' => $plan->planned_date->toDateString(),
            'notes' => $plan->notes,
            'status' => $plan->status(),
            'paid_on' => $plan->payment?->payment_date?->toDateString(),
            'created_by' => $plan->createdBy->only(['id', 'name']),
            'order' => $this->orderRow($plan->purchaseOrder),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function orderRow(PurchaseOrder $order): array
    {
        return [
            'id' => $order->id,
            'po_number' => $order->po_number,
            'supplier' => $order->supplier?->only(['id', 'name']),
            'branch' => $order->branch?->only(['id', 'name']),
            'currency' => $order->currency?->code,
            'balance' => $order->balance(),
            // The day agreed; null until a shipment sets it.
            'due_date' => $this->schedule->dueDate($order)?->toDateString(),
        ];
    }
}
