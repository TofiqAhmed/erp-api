<?php

namespace App\Modules\Inventory\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SaleImportResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'sale_date' => $this->sale_date?->format('Y-m-d'),
            'source_label' => $this->source_label,
            'total_rows' => $this->total_rows,
            'matched_rows' => $this->matched_rows,
            'unmatched_rows' => $this->unmatched_rows,
            'total_value' => (float) ($this->total_value_sum ?? 0),
            'total_consumption' => (float) ($this->total_consumption_sum ?? 0),
            'total_gross_profit' => (float) ($this->total_gross_profit_sum ?? 0),
            'branch' => $this->whenLoaded('branch', fn () => [
                'id' => $this->branch->id,
                'name' => $this->branch->name,
            ]),
        ];
    }
}
