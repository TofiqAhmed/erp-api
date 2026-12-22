<?php

namespace App\Modules\Procurement\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Name, group, country, contact details and credit days come from the Tally
 * ledger; only the currency and payment terms are the ERP's own.
 */
class UpdateSupplierRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('update', $this->route('supplier'));
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'currency_id' => ['nullable', 'integer', 'exists:currencies,id'],
            'payment_terms' => ['nullable', 'string', 'max:255'],
        ];
    }
}
