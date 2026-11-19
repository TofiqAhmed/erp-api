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
            'order_date' => $this->order_date,
            'payment_type' => $this->payment_type,
            'status' => $this->status,
            'exchange_rate_to_sar' => $this->exchange_rate_to_sar,
            'war_surcharge_amount' => $this->war_surcharge_amount,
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
                'product' => $item->relationLoaded('product') ? $item->product->only(['id', 'sku', 'name']) : null,
                'description' => $item->description,
                'qty' => $item->qty,
                'uom' => $item->relationLoaded('uom') ? $item->uom->only(['id', 'code']) : null,
                'price_per_unit' => $item->price_per_unit,
                'price_basis' => $item->price_basis,
                'line_amount' => $item->line_amount,
                'packing_description' => $item->packing_description,
            ])),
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
