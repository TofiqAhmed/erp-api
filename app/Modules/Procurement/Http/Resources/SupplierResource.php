<?php

namespace App\Modules\Procurement\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SupplierResource extends JsonResource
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
            'code' => $this->code,
            'name' => $this->name,
            'tally_group' => $this->tally_group,
            'country_name' => $this->country_name ?? ($this->relationLoaded('country') ? $this->country?->name : null),
            'contact_name' => $this->contact_name,
            'phone' => $this->phone,
            'email' => $this->email,
            'address' => $this->address,
            'payment_terms' => $this->payment_terms,
            'payment_days' => $this->payment_days,
            'balance' => $this->whenHas('balance'),
            'is_active' => $this->is_active,
            'company_id' => $this->company_id,
            'country' => $this->whenLoaded('country', fn () => $this->country?->only(['id', 'name', 'iso2'])),
            'currency' => $this->whenLoaded('currency', fn () => $this->currency?->only(['id', 'code', 'symbol'])),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
