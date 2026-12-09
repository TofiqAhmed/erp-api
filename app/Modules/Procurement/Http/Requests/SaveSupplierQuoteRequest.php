<?php

namespace App\Modules\Procurement\Http\Requests;

use App\Modules\Procurement\Models\SupplierQuote;
use App\Modules\Procurement\Models\SupplierQuoteItem;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Creates or replaces a quote: the same fields either way.
 */
class SaveSupplierQuoteRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()->can('quotes.manage');
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'supplier_id' => ['required', 'integer', 'exists:suppliers,id'],
            'quoted_at' => ['required', 'date', 'before_or_equal:today'],
            'channel' => ['required', Rule::in(SupplierQuote::CHANNELS)],
            'contact_person' => ['nullable', 'string', 'max:255'],
            'currency_id' => ['required', 'integer', 'exists:currencies,id'],
            'exchange_rate_to_sar' => ['nullable', 'numeric', 'gt:0'],
            'incoterm' => ['nullable', Rule::in(SupplierQuote::INCOTERMS)],
            'valid_until' => ['nullable', 'date', 'after_or_equal:quoted_at'],
            'payment_days' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'shipping_days' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'reference' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'items.*.price' => ['required', 'numeric', 'gt:0'],
            'items.*.price_basis' => ['required', Rule::in(SupplierQuoteItem::PRICE_BASES)],
            'items.*.cost_sar' => ['nullable', 'numeric', 'gt:0'],
            'items.*.notes' => ['nullable', 'string', 'max:255'],
        ];
    }
}
