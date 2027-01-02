<?php

namespace App\Modules\Access\Http\Requests;

use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class StoreUserRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        // Linking an employee also needs the right to see employees.
        return $this->user()->can('create', User::class)
            && (! $this->filled('employee_id') || $this->user()->can('employees.view'));
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'required', 'email', 'max:255', 'unique:users,email',
                Rule::when($this->filled('employee_id'), [Rule::unique('hr_employees', 'email')->ignore($this->integer('employee_id'))]),
            ],
            // The employee this login is for; they must not have one already.
            'employee_id' => ['nullable', 'integer', Rule::exists('hr_employees', 'id')->whereNull('user_id')->whereNull('deleted_at')],
            'password' => ['required', 'string', Password::min(8)->letters()->numbers()],
            'employee_code' => ['nullable', 'string', 'max:255'],
            'company_id' => ['nullable', 'integer', 'exists:companies,id'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'is_active' => ['sometimes', 'boolean'],
            // One role or several; 'role' is the older single-role form.
            'role' => ['required_without:roles', 'nullable', 'string', 'exists:roles,name', Rule::notIn($this->user()->rolesNotAssignable())],
            'roles' => ['required_without:role', 'array', 'min:1', 'max:20'],
            'roles.*' => ['string', 'distinct', 'exists:roles,name', Rule::notIn($this->user()->rolesNotAssignable())],
            'department_ids' => ['sometimes', 'array'],
            'department_ids.*' => ['integer', 'exists:departments,id'],
            'org_scope' => ['required', 'array'],
            'org_scope.scope_type' => ['required', 'in:global,region,country,company,branch'],
            'org_scope.scope_id' => ['nullable', 'integer'],
        ];
    }
}
