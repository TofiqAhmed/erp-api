<?php

namespace App\Modules\Procurement\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdatePurchaseOrderRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()->can('update', $this->route('purchase_order'));
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'supplier_id' => ['sometimes', 'integer', 'exists:suppliers,id'],
            'order_date' => ['sometimes', 'date'],
            'currency_id' => ['sometimes', 'integer', 'exists:currencies,id'],
            'exchange_rate_to_sar' => ['sometimes', 'numeric', 'min:0'],
            'war_surcharge_amount' => ['sometimes', 'numeric', 'min:0'],
            'payment_type' => ['sometimes', 'in:CASH,CREDIT'],
            'notes' => ['nullable', 'string'],

            'items' => ['sometimes', 'array', 'min:1'],
            'items.*.product_id' => ['required_with:items', 'integer', 'exists:products,id'],
            'items.*.description' => ['nullable', 'string', 'max:255'],
            'items.*.qty' => ['required_with:items', 'numeric', 'min:0.001'],
            'items.*.uom_id' => ['required_with:items', 'integer', 'exists:units_of_measure,id'],
            'items.*.price_per_unit' => ['required_with:items', 'numeric', 'min:0'],
            'items.*.price_basis' => ['required_with:items', 'in:PER_MT,PER_BAG'],
            'items.*.packing_description' => ['nullable', 'string'],
        ];
    }
}
