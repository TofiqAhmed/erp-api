<?php

namespace App\Modules\Procurement\Http\Requests;

use App\Modules\Access\Services\ScopeResolver;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

class StorePurchaseOrderRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()->can('purchase-orders.create');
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
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'supplier_id' => ['required', 'integer', 'exists:suppliers,id'],
            'order_date' => ['required', 'date'],
            'currency_id' => ['required', 'integer', 'exists:currencies,id'],
            'exchange_rate_to_sar' => ['required', 'numeric', 'min:0'],
            'payment_type' => ['required', 'in:CASH,CREDIT'],
            'payment_days' => ['nullable', 'integer', 'min:0'],
            'incoterm' => ['nullable', 'in:FOB,CNF,CIF,EXW'],
            'shipping_days' => ['nullable', 'integer', 'min:0'],
            'container_count' => ['nullable', 'integer', 'min:1'],
            'notes' => ['nullable', 'string'],

            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'items.*.description' => ['nullable', 'string', 'max:255'],
            'items.*.qty' => ['required', 'numeric', 'min:0.001'],
            'items.*.order_qty' => ['nullable', 'numeric', 'min:0'],
            'items.*.uom_id' => ['required', 'integer', 'exists:units_of_measure,id'],
            'items.*.price_per_unit' => ['required', 'numeric', 'min:0'],
            'items.*.price_basis' => ['required', 'in:PER_MT,PER_BAG,PER_CTN'],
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

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $branchId = $this->integer('branch_id');

            if (! $branchId) {
                return;
            }

            $branchIds = app(ScopeResolver::class)->accessibleBranchIds($this->user());

            if ($branchIds !== null && ! in_array($branchId, $branchIds, true)) {
                $validator->errors()->add('branch_id', 'You do not have access to this branch.');
            }
        });
    }
}
