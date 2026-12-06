<?php

namespace App\Modules\Hr\Http\Requests;

use App\Modules\Access\Services\ScopeResolver;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveEmployeeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('hr.manage');
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $employee = $this->route('employee');
        $branchIds = app(ScopeResolver::class)->accessibleBranchIds($this->user());
        $money = ['nullable', 'numeric', 'min:0', 'max:9999999999'];

        return [
            'branch_id' => ['required', 'integer', 'exists:branches,id', Rule::when($branchIds !== null, [Rule::in($branchIds ?? [])])],
            'employee_code' => ['required', 'string', 'max:50', Rule::unique('hr_employees')->ignore($employee)],
            'name' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255', Rule::unique('hr_employees')->ignore($employee)],
            'job_title' => ['nullable', 'string', 'max:255'],
            'is_saudi' => ['required', 'boolean'],
            'joining_date' => ['required', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:joining_date'],
            'basic_salary' => ['required', 'numeric', 'min:0', 'max:9999999999'],
            'housing_allowance' => $money,
            'transport_allowance' => $money,
            'other_allowance' => $money,
            'leave_taken_before' => ['nullable', 'integer', 'min:0', 'max:2000'],
            'tickets_used_before' => ['nullable', 'integer', 'min:0', 'max:100'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['branch_id.in' => 'You can only add employees to your own branches.'];
    }
}
