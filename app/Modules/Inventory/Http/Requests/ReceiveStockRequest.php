<?php

namespace App\Modules\Inventory\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class ReceiveStockRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        if (! $this->user()->can('inventory.receive')) {
            return false;
        }

        $shipment = $this->route('shipment');

        return $shipment->status === 'COMPLETE';
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'warehouse_id' => ['required', 'integer', 'exists:warehouses,id'],
            'receipts' => ['required', 'array', 'min:1'],
            'receipts.*.shipment_item_id' => ['required', 'integer', 'exists:shipment_items,id'],
            'receipts.*.batch_number' => ['required', 'string', 'max:60'],
            'receipts.*.manufacture_date' => ['nullable', 'date'],
            'receipts.*.expiry_date' => ['nullable', 'date', 'after:receipts.*.manufacture_date'],
            'receipts.*.unit_cost_sar' => ['nullable', 'numeric', 'min:0'],
        ];
    }
}
