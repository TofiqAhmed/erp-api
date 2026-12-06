<?php

namespace App\Modules\Procurement\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Procurement\Http\Requests\StorePurchaseOrderPaymentRequest;
use App\Modules\Procurement\Http\Resources\PurchaseOrderPaymentResource;
use App\Modules\Procurement\Models\PurchaseOrder;
use App\Modules\Procurement\Models\PurchaseOrderPayment;
use Illuminate\Http\JsonResponse;

class PurchaseOrderPaymentController extends Controller
{
    public function store(StorePurchaseOrderPaymentRequest $request, PurchaseOrder $purchaseOrder): JsonResponse
    {
        $payment = $purchaseOrder->payments()->create([
            ...$request->validated(),
            'created_by' => $request->user()->id,
        ]);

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
