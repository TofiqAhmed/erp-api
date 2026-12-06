<?php

namespace App\Modules\Procurement\Services;

use App\Modules\Procurement\Models\PurchaseOrder;
use Carbon\Carbon;

class PurchaseOrderPaymentSchedule
{
    /**
     * When the order's balance is due: the earliest payment due date among
     * its shipments; failing that, the earliest shipment B/L date plus the
     * order's credit days. Null when neither can be worked out yet.
     *
     * Expects the order's shipmentItems.shipment to be loaded.
     */
    public function dueDate(PurchaseOrder $order): ?Carbon
    {
        $shipments = $order->shipmentItems->pluck('shipment')->filter()->unique('id');

        $explicit = $shipments->pluck('payment_due_date')->filter()->sort()->first();

        if ($explicit !== null) {
            return $explicit->copy();
        }

        if ($order->payment_days === null) {
            return null;
        }

        $billOfLading = $shipments->pluck('bl_date')->filter()->sort()->first();

        return $billOfLading?->copy()->addDays($order->payment_days);
    }
}
