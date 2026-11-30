<?php

namespace App\Modules\Procurement\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ReviseChargesRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()->can('reviseCharges', $this->route('purchase_order'));
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.id' => [
                'required',
                'integer',
                'distinct',
                Rule::exists('purchase_order_items', 'id')->where('purchase_order_id', $this->route('purchase_order')->id),
            ],
            'items.*.freight_amount' => ['present', 'nullable', 'numeric', 'min:0'],
            'items.*.additional_cost' => ['present', 'nullable', 'numeric', 'min:0'],
            // Left out, the line keeps its markup.
            'items.*.markup_percent' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:10000'],
        ];
    }
}
