<?php

namespace App\Modules\ImportExport\Http\Requests;

use App\Modules\Access\Services\ScopeResolver;
use App\Modules\ImportExport\Http\Requests\Concerns\ValidatesContainerContents;
use App\Modules\ImportExport\Models\Shipment;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

class StoreShipmentRequest extends FormRequest
{
    use ValidatesContainerContents;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()->can('create', Shipment::class);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'bl_number' => ['required', 'string', 'max:60'],
            'bl_date' => ['nullable', 'date'],
            'supplier_id' => ['required', 'integer', 'exists:suppliers,id'],
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'fasah_number' => ['nullable', 'string', 'max:60'],
            'eta_date' => ['nullable', 'date'],
            'payment_due_date' => ['nullable', 'date'],

            'containers' => ['required', 'array', 'min:1'],
            'containers.*.container_number' => ['required', 'string', 'max:60'],
            'containers.*.items' => ['required', 'array', 'min:1'],
            'containers.*.items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'containers.*.items.*.purchase_order_item_id' => ['nullable', 'integer', 'exists:purchase_order_items,id'],
            'containers.*.items.*.qty' => ['required', 'numeric', 'min:0.001'],

            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'items.*.purchase_order_item_id' => ['nullable', 'integer', 'exists:purchase_order_items,id'],
            'items.*.item_description' => ['nullable', 'string', 'max:255'],
            'items.*.qty' => ['required', 'numeric', 'min:0.001'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $this->validateContainerContents($validator);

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
