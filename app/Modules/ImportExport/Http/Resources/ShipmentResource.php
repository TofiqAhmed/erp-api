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
            'bl_date' => $this->bl_date?->toDateString(),
            'fasah_number' => $this->fasah_number,
            'status' => $this->status,
            'eta_date' => $this->eta_date?->toDateString(),
            'payment_due_date' => $this->payment_due_date?->toDateString(),
            'supplier' => $this->whenLoaded('supplier', fn () => $this->supplier->only(['id', 'code', 'name'])),
            'branch' => $this->whenLoaded('branch', fn () => $this->branch->only(['id', 'name', 'code'])),
            'created_by' => $this->whenLoaded('createdBy', fn () => $this->createdBy->only(['id', 'name'])),
            'purchase_order' => $this->whenLoaded('items', function () {
                $po = $this->items->first(fn ($item) => $item->purchaseOrderItem?->purchaseOrder)
                    ?->purchaseOrderItem?->purchaseOrder;

                return $po?->only(['id', 'po_number']);
            }),
            'containers' => $this->whenLoaded('containers', fn () => $this->containers->map(fn ($container) => [
                'id' => $container->id,
                'container_number' => $container->container_number,
                'qty_declared' => $container->qty_declared,
                'qty_offloaded' => $container->qty_offloaded,
                'balance' => $container->balance,
                'status' => $container->status,
                'unloaded_at' => $container->unloaded_at,
                'remarks' => $container->remarks,
                'items' => $container->relationLoaded('items')
                    ? $container->items->map(fn ($item) => [
                        'id' => $item->id,
                        'product_id' => $item->product_id,
                        'product_name' => $item->product?->name,
                        'purchase_order_item_id' => $item->purchase_order_item_id,
                        'qty' => $item->qty,
                        'qty_offloaded' => $item->qty_offloaded,
                    ])
                    : [],
            ])),
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn ($item) => [
                'id' => $item->id,
                'product' => $item->relationLoaded('product') ? [
                    ...$item->product->only(['id', 'sku', 'name']),
                    'category' => $item->product->relationLoaded('category')
                        ? $item->product->category?->only(['id', 'name'])
                        : null,
                ] : null,
                'item_description' => $item->item_description,
                'qty' => $item->qty,
                'purchase_order_item_id' => $item->purchase_order_item_id,
                // Order unit/order qty/item unit/weight/price, shown for
                // reference — not stored on the shipment item itself.
                'purchase_order_item' => $item->relationLoaded('purchaseOrderItem') && $item->purchaseOrderItem
                    ? [
                        'id' => $item->purchaseOrderItem->id,
                        'order_qty' => $item->purchaseOrderItem->order_qty,
                        'price_basis' => $item->purchaseOrderItem->price_basis,
                        'price_per_unit' => $item->purchaseOrderItem->price_per_unit,
                        'uom' => $item->purchaseOrderItem->relationLoaded('uom') && $item->purchaseOrderItem->uom
                            ? $item->purchaseOrderItem->uom->only(['id', 'code'])
                            : null,
                        'packings' => $item->purchaseOrderItem->relationLoaded('packings')
                            ? $item->purchaseOrderItem->packings->map(fn ($packing) => [
                                'pack_weight_value' => $packing->pack_weight_value,
                            ])
                            : [],
                    ]
                    : null,
            ])),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
