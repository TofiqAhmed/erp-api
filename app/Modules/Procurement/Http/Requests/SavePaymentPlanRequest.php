<?php

namespace App\Modules\Procurement\Http\Requests;

use App\Modules\Procurement\Models\PurchaseOrder;
use App\Modules\Procurement\Models\PurchaseOrderPaymentPlan;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/** Plans a payment, or changes a plan; a plan stays with its order. */
class SavePaymentPlanRequest extends FormRequest
{
    private ?PurchaseOrder $order = null;

    /** The order planned for, found only within the user's own branches. */
    public function order(): PurchaseOrder
    {
        return $this->order ??= PurchaseOrder::query()
            ->with('payments')
            ->findOrFail($this->plan()->purchase_order_id ?? $this->integer('purchase_order_id'));
    }

    public function authorize(): bool
    {
        return $this->user()->can('purchase-orders.plan-payments') && $this->user()->can('planPayments', $this->order());
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        // A day already gone may stay while the rest of the plan is changed.
        $kept = $this->plan()?->planned_date->toDateString();
        $earliest = $kept !== null && $this->input('planned_date') === $kept ? $kept : PurchaseOrderPaymentPlan::today();

        return [
            'amount' => ['required', 'numeric', 'gt:0'],
            'planned_date' => ['required', 'date_format:Y-m-d', "after_or_equal:{$earliest}"],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['planned_date.after_or_equal' => 'The planned date cannot be in the past.'];
    }

    /**
     * The plans of an order cannot come to more than is left to pay.
     *
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $left = $this->order()->unplannedBalance($this->plan());

            if (is_numeric($this->input('amount')) && round((float) $this->input('amount'), 2) > $left) {
                $validator->errors()->add('amount', 'Only '.number_format($left, 2).' of this order is left to plan.');
            }
        }];
    }

    private function plan(): ?PurchaseOrderPaymentPlan
    {
        return $this->route('payment_plan');
    }
}
