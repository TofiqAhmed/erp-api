<?php

namespace App\Modules\ImportExport\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateShipmentRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()->can('update', $this->route('shipment'));
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'bl_number' => ['sometimes', 'string', 'max:60'],
            'bl_date' => ['nullable', 'date'],
            'supplier_id' => ['sometimes', 'integer', 'exists:suppliers,id'],
            'branch_id' => ['sometimes', 'integer', 'exists:branches,id'],
            'fasah_number' => ['nullable', 'string', 'max:60'],
            'eta_date' => ['nullable', 'date'],
            'payment_due_date' => ['nullable', 'date'],

            'containers' => ['sometimes', 'array', 'min:1'],
            'containers.*.container_number' => ['required', 'string', 'max:60'],
            'containers.*.qty_declared' => ['required', 'numeric', 'min:0.001'],

            'items' => ['sometimes', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'items.*.purchase_order_item_id' => ['nullable', 'integer', 'exists:purchase_order_items,id'],
            'items.*.item_description' => ['nullable', 'string', 'max:255'],
            'items.*.qty' => ['required', 'numeric', 'min:0.001'],
        ];
    }
}
