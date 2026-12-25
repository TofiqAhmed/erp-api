<?php

namespace App\Modules\Procurement\Http\Resources;

use App\Modules\Procurement\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProductResource extends JsonResource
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
            'sku' => $this->sku,
            'part_no' => $this->part_no,
            'origin' => Product::originOf($this->part_no),
            'name' => $this->name,
            'description' => $this->description,
            'unit' => $this->unit,
            'per_unit' => $this->per_unit,
            'pcs_per_unit' => $this->resource->tallyPcsPerUnit ?? $this->pcs_per_unit,
            'pcs_per_unit_from_tally' => $this->resource->tallyPcsPerUnit !== null,
            'shelf_life_days' => $this->shelf_life_days,
            'is_active' => $this->is_active,
            'weight' => $this->weight,
            'category' => $this->whenLoaded('category', fn () => [
                'id' => $this->category->id,
                'code' => $this->category->code,
                'name' => $this->category->name,
            ]),
            'default_uom' => $this->whenLoaded('defaultUom', fn () => [
                'id' => $this->defaultUom->id,
                'code' => $this->defaultUom->code,
                'name' => $this->defaultUom->name,
            ]),
            'weight_uom' => $this->whenLoaded('weightUom', fn () => $this->weightUom ? [
                'id' => $this->weightUom->id,
                'code' => $this->weightUom->code,
                'name' => $this->weightUom->name,
            ] : null),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
