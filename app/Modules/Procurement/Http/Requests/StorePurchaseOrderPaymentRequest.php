<?php

namespace App\Modules\Procurement\Http\Requests;

use App\Modules\Procurement\Models\PurchaseOrder;
use App\Modules\Procurement\Models\PurchaseOrderPayment;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StorePurchaseOrderPaymentRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()->can('managePayments', $this->route('purchase_order'));
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'amount' => ['required', 'numeric', 'gt:0'],
            'payment_date' => ['required', 'date'],
            'reason_type' => ['required', Rule::in(PurchaseOrderPayment::REASON_TYPES)],
            'reason' => ['required', 'string', 'max:255'],
            'reference' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:2000'],
            // The plan this payment carries out, if any.
            'payment_plan_id' => ['nullable', 'integer', Rule::exists('purchase_order_payment_plans', 'id')
                ->where('purchase_order_id', $this->route('purchase_order')->id)
                ->whereNull('purchase_order_payment_id')],
        ];
    }

    /**
     * A payment can't push the total paid past the order's amount.
     *
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            /** @var PurchaseOrder $order */
            $order = $this->route('purchase_order');
            $balance = round((float) $order->pi_amount - (float) $order->payments()->sum('amount'), 2);

            if ($this->filled('amount') && is_numeric($this->input('amount')) && round((float) $this->input('amount'), 2) > $balance) {
                $validator->errors()->add('amount', 'The amount exceeds the outstanding balance of '.number_format(max($balance, 0), 2).'.');
            }
        }];
    }
}
