<?php

namespace App\Modules\Procurement\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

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
            'order_ref' => ['nullable', 'string', 'max:60'],
            'supplier_id' => ['sometimes', 'integer', 'exists:suppliers,id'],
            'order_date' => ['sometimes', 'date'],
            'currency_id' => ['sometimes', 'integer', 'exists:currencies,id'],
            'exchange_rate_to_sar' => ['sometimes', 'numeric', 'min:0'],
            'payment_type' => ['sometimes', 'in:CASH,CREDIT'],
            'payment_days' => ['nullable', 'integer', 'min:0'],
            'incoterm' => ['nullable', 'in:FOB,CNF,CIF,EXW'],
            'shipping_days' => ['nullable', 'integer', 'min:0'],
            'container_count' => ['nullable', 'integer', 'min:1'],
            'notes' => ['nullable', 'string'],

            'items' => ['sometimes', 'array', 'min:1'],
            // Sent for lines that already exist, so they are updated in place
            // and stay linked to their shipments.
            'items.*.id' => ['nullable', 'integer', 'distinct', Rule::exists('purchase_order_items', 'id')->where('purchase_order_id', $this->route('purchase_order')->id)],
            'items.*.product_id' => ['required_with:items', 'integer', 'exists:products,id'],
            'items.*.description' => ['nullable', 'string', 'max:255'],
            'items.*.qty' => ['required_with:items', 'numeric', 'min:0.001'],
            'items.*.order_qty' => ['nullable', 'numeric', 'min:0'],
            'items.*.uom_id' => ['required_with:items', 'integer', 'exists:units_of_measure,id'],
            'items.*.price_per_unit' => ['required_with:items', 'numeric', 'min:0'],
            'items.*.price_basis' => ['required_with:items', 'in:PER_MT,PER_BAG,PER_CTN'],
            'items.*.additional_cost' => ['nullable', 'numeric', 'min:0'],
            'items.*.freight_amount' => ['nullable', 'numeric', 'min:0'],
            'items.*.direct_cost' => ['nullable', 'numeric', 'min:0'],
            'items.*.markup_percent' => ['nullable', 'numeric', 'min:0'],
            'items.*.selling_price' => ['nullable', 'numeric', 'min:0'],
            'items.*.packing_description' => ['nullable', 'string'],
            'items.*.packings' => ['sometimes', 'array'],
            'items.*.packings.*.pack_weight_value' => ['required_with:items.*.packings', 'numeric', 'min:0'],
            'items.*.packings.*.pack_weight_unit' => ['sometimes', 'in:KG,PCS'],
        ];
    }

    /**
     * Lines already booked on a shipment can't be removed, switched to another
     * product or reduced below the quantity shipped.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty() || ! $this->has('items')) {
                return;
            }

            $order = $this->route('purchase_order');
            $submitted = collect($this->input('items'))->whereNotNull('id')->keyBy('id');
            $shipped = $order->shipmentItems()->get()->groupBy('purchase_order_item_id');

            foreach ($order->items()->with('product')->whereKey($shipped->keys())->get() as $item) {
                $line = $submitted->get($item->id);
                $shippedQty = (float) $shipped->get($item->id)->sum('qty');

                if ($line === null || (int) $line['product_id'] !== $item->product_id) {
                    $validator->errors()->add('items', "{$item->product->name} is already on a shipment, so it can't be removed or changed.");
                } elseif ((float) $line['qty'] < $shippedQty) {
                    $validator->errors()->add('items', "{$item->product->name} can't be less than the ".($shippedQty + 0).' already shipped.');
                }
            }
        });
    }
}
