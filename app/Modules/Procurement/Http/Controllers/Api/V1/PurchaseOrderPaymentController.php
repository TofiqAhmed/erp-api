<?php

namespace App\Modules\Procurement\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Procurement\Http\Requests\StorePurchaseOrderPaymentRequest;
use App\Modules\Procurement\Http\Resources\PurchaseOrderPaymentResource;
use App\Modules\Procurement\Models\PurchaseOrder;
use App\Modules\Procurement\Models\PurchaseOrderPayment;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class PurchaseOrderPaymentController extends Controller
{
    public function store(StorePurchaseOrderPaymentRequest $request, PurchaseOrder $purchaseOrder): JsonResponse
    {
        $data = $request->validated();

        $payment = DB::transaction(function () use ($data, $purchaseOrder, $request): PurchaseOrderPayment {
            $payment = $purchaseOrder->payments()->create([
                ...Arr::except($data, 'payment_plan_id'),
                'created_by' => $request->user()->id,
            ]);

            if (isset($data['payment_plan_id'])) {
                $purchaseOrder->paymentPlans()->whereKey($data['payment_plan_id'])->update(['purchase_order_payment_id' => $payment->id]);
            }

            return $payment;
        });

        return (new PurchaseOrderPaymentResource($payment->load('createdBy')))->response()->setStatusCode(201);
    }

    public function destroy(PurchaseOrder $purchaseOrder, PurchaseOrderPayment $payment): JsonResponse
    {
        abort_unless($payment->purchase_order_id === $purchaseOrder->id, 404);
        $this->authorize('managePayments', $purchaseOrder);

        // Once the order is fully paid its payment record is final.
        abort_if(
            $purchaseOrder->paymentStatus() === 'PAID',
            422,
            'This order is fully paid, so its payments are locked and can no longer be removed.'
        );

        $payment->delete();

        return response()->json(status: 204);
    }
}
