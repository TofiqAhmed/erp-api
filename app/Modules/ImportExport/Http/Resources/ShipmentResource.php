<?php

namespace App\Modules\ImportExport\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ShipmentResource extends JsonResource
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
            'bl_number' => $this->bl_number,
            'fasah_number' => $this->fasah_number,
            'status' => $this->status,
            'eta_date' => $this->eta_date,
            'supplier' => $this->whenLoaded('supplier', fn () => $this->supplier->only(['id', 'code', 'name'])),
            'branch' => $this->whenLoaded('branch', fn () => $this->branch->only(['id', 'name', 'code'])),
            'created_by' => $this->whenLoaded('createdBy', fn () => $this->createdBy->only(['id', 'name'])),
            'containers' => $this->whenLoaded('containers', fn () => $this->containers->map(fn ($container) => [
                'id' => $container->id,
                'container_number' => $container->container_number,
                'qty_declared' => $container->qty_declared,
                'qty_offloaded' => $container->qty_offloaded,
                'balance' => $container->balance,
                'status' => $container->status,
                'unloaded_at' => $container->unloaded_at,
            ])),
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn ($item) => [
                'id' => $item->id,
                'product' => $item->relationLoaded('product') ? $item->product->only(['id', 'sku', 'name']) : null,
                'item_description' => $item->item_description,
                'packing_description' => $item->packing_description,
                'qty' => $item->qty,
                'purchase_order_item_id' => $item->purchase_order_item_id,
            ])),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
