<?php

namespace App\Modules\Procurement\Http\Requests;

use App\Modules\Inventory\Services\PackSizeService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Name, part number, unit, category and whether the product is active come
 * from Tally; only what Tally does not keep can be changed in the ERP.
 */
class UpdateProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('products.manage');
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'description' => ['nullable', 'string'],
            'weight' => ['nullable', 'numeric', 'min:0'],
            'weight_uom_id' => ['nullable', 'integer', 'exists:units_of_measure,id'],
            'shelf_life_days' => ['nullable', 'integer', 'min:0'],
            'pcs_per_unit' => ['sometimes', 'nullable', 'integer', 'min:'.PackSizeService::MIN, 'max:'.PackSizeService::MAX],
        ];
    }
}
