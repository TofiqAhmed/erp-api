<?php

namespace App\Modules\Procurement\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateProductRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()->can('products.manage');
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $product = $this->route('product');

        return [
            'category_id' => ['sometimes', 'integer', 'exists:product_categories,id'],
            'sku' => ['sometimes', 'string', 'max:50', 'unique:products,sku,'.$product->id],
            'name' => ['sometimes', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'default_uom_id' => ['sometimes', 'integer', 'exists:units_of_measure,id'],
            'weight' => ['nullable', 'numeric', 'min:0'],
            'weight_uom_id' => ['nullable', 'integer', 'exists:units_of_measure,id'],
            'shelf_life_days' => ['nullable', 'integer', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
