<?php

namespace App\Modules\Inventory\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class StockBatchResource extends JsonResource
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
            'batch_number' => $this->batch_number,
            'qty_received' => $this->qty_received,
            'qty_remaining' => $this->qty_remaining,
            'manufacture_date' => $this->manufacture_date,
            'expiry_date' => $this->expiry_date,
            'days_until_expiry' => $this->days_until_expiry,
            'is_near_expiry' => $this->is_near_expiry,
            'status' => $this->status,
            'product' => $this->whenLoaded('product', fn () => $this->product->only(['id', 'sku', 'name'])),
            'warehouse' => $this->whenLoaded('warehouse', fn () => $this->warehouse->only(['id', 'name', 'city'])),
        ];
    }
}
