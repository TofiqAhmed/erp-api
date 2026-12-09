<?php

namespace App\Modules\Procurement\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A whole quote with all the items it priced, for viewing and editing.
 */
class SupplierQuoteResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'quoted_at' => $this->quoted_at?->toDateString(),
            'channel' => $this->channel,
            'contact_person' => $this->contact_person,
            'incoterm' => $this->incoterm,
            'valid_until' => $this->valid_until?->toDateString(),
            'is_valid' => $this->isValid(),
            'payment_days' => $this->payment_days,
            'shipping_days' => $this->shipping_days,
            'exchange_rate_to_sar' => $this->exchange_rate_to_sar,
            'reference' => $this->reference,
            'notes' => $this->notes,
            'supplier' => $this->whenLoaded('supplier', fn () => $this->supplier->only(['id', 'code', 'name'])),
            'branch' => $this->whenLoaded('branch', fn () => $this->branch->only(['id', 'name', 'code'])),
            'currency' => $this->whenLoaded('currency', fn () => $this->currency->only(['id', 'code', 'symbol'])),
            'created_by' => $this->whenLoaded('createdBy', fn () => $this->createdBy->only(['id', 'name'])),
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn ($item) => [
                'id' => $item->id,
                'product' => $item->relationLoaded('product') ? $item->product->only(['id', 'sku', 'part_no', 'name', 'unit']) : null,
                'price' => $item->price,
                'price_basis' => $item->price_basis,
                'cost_sar' => $item->cost_sar,
                'notes' => $item->notes,
            ])),
            'created_at' => $this->created_at,
        ];
    }
}
