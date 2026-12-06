<?php

namespace App\Modules\Procurement\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PurchaseOrderResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'po_number' => $this->po_number,
            'order_ref' => $this->order_ref,
            'tally_import_number' => $this->tally_import_number,
            'order_date' => $this->order_date,
            'payment_type' => $this->payment_type,
            'payment_days' => $this->payment_days,
            'incoterm' => $this->incoterm,
            'shipping_days' => $this->shipping_days,
            'container_count' => $this->container_count,
            'status' => $this->status,
            'exchange_rate_to_sar' => $this->exchange_rate_to_sar,
            'pi_amount' => $this->pi_amount,
            'total_sar_amount' => $this->total_sar_amount,
            'notes' => $this->notes,
            'branch' => $this->whenLoaded('branch', fn () => $this->branch->only(['id', 'name', 'code'])),
            'supplier' => $this->whenLoaded('supplier', fn () => $this->supplier->only(['id', 'code', 'name'])),
            'currency' => $this->whenLoaded('currency', fn () => $this->currency->only(['id', 'code', 'symbol'])),
            'created_by' => $this->whenLoaded('createdBy', fn () => $this->createdBy->only(['id', 'name'])),
            'approved_by' => $this->whenLoaded('approvedBy', fn () => $this->approvedBy?->only(['id', 'name'])),
            'approved_at' => $this->approved_at,
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn ($item) => [
                'id' => $item->id,
                'product' => $item->relationLoaded('product') ? [
                    ...$item->product->only(['id', 'sku', 'name']),
                    'category' => $item->product->relationLoaded('category')
                        ? $item->product->category?->only(['id', 'name'])
                        : null,
                ] : null,
                'description' => $item->description,
                'qty' => $item->qty,
                'order_qty' => $item->order_qty,
                'uom' => $item->relationLoaded('uom') ? $item->uom->only(['id', 'code']) : null,
                'price_per_unit' => $item->price_per_unit,
                'price_basis' => $item->price_basis,
                'line_amount' => $item->line_amount,
                'additional_cost' => $item->additional_cost,
                'freight_amount' => $item->freight_amount,
                'direct_cost' => $item->direct_cost,
                'markup_percent' => $item->markup_percent,
                'selling_price' => $item->selling_price,
                'packing_description' => $item->packing_description,
                'packings' => $item->relationLoaded('packings') ? $item->packings->map(fn ($packing) => [
                    'id' => $packing->id,
                    'pack_weight_value' => $packing->pack_weight_value,
                    'pack_weight_unit' => $packing->pack_weight_unit,
                ]) : [],
            ])),
            // Newest first.
            'charge_revisions' => $this->whenLoaded('chargeRevisions', fn () => $this->chargeRevisions
                ->sortByDesc('id')
                ->values()
                ->map(fn ($revision) => [
                    'id' => $revision->id,
                    'reason' => $revision->reason,
                    'changes' => $revision->changes,
                    'revised_by' => $revision->revisedBy?->only(['id', 'name']),
                    'created_at' => $revision->created_at,
                ])),
            'documents' => $this->whenLoaded('documents', fn () => PurchaseOrderDocumentResource::collection($this->documents)),
            'payments' => $this->whenLoaded('payments', fn () => PurchaseOrderPaymentResource::collection($this->payments)),
            'paid_amount' => $this->whenLoaded('payments', fn () => number_format($this->payments->sum('amount'), 2, '.', '')),
            'balance_amount' => $this->whenLoaded('payments', fn () => number_format(max(0, (float) $this->pi_amount - (float) $this->payments->sum('amount')), 2, '.', '')),
            'payment_status' => $this->whenLoaded('payments', fn () => $this->paymentStatus()),
            'container_quantities' => $this->when($this->relationLoaded('shipmentItems'), fn () => $this->containerQuantities()),
            'shipments' => $this->when($this->relationLoaded('shipmentItems'), fn () => $this->shipmentItems
                ->pluck('shipment')
                ->filter()
                ->unique('id')
                ->values()
                ->map(fn ($shipment) => $shipment->only(['id', 'bl_number', 'status', 'eta_date']))),
            'current_approval_request' => $this->whenLoaded('approvalRequests', function () {
                $request = $this->approvalRequests->sortByDesc('requested_at')->first();

                return $request ? [
                    'id' => $request->id,
                    'status' => $request->status,
                    'current_step_order' => $request->current_step_order,
                    'requested_at' => $request->requested_at,
                    'completed_at' => $request->completed_at,
                ] : null;
            }),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
