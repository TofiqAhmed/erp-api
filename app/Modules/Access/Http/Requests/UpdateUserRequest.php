<?php

namespace App\Modules\Access\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class UpdateUserRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()->can('update', $this->route('user'));
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $user = $this->route('user');

        return [
            'name' => ['sometimes', 'string', 'max:255'],
            'email' => ['sometimes', 'email', 'max:255', 'unique:users,email,'.$user->id],
            'password' => ['sometimes', 'string', Password::min(8)->letters()->numbers()],
            'employee_code' => ['nullable', 'string', 'max:255'],
            'company_id' => ['nullable', 'integer', 'exists:companies,id'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            // Nobody can lock themselves out.
            'is_active' => ['sometimes', 'boolean', Rule::when($this->user()->is($user), ['accepted'])],
            // One role or several; 'role' is the older single-role form.
            'role' => ['sometimes', 'nullable', 'string', 'exists:roles,name', Rule::notIn($this->user()->rolesNotAssignable())],
            'roles' => ['sometimes', 'array', 'min:1', 'max:20'],
            'roles.*' => ['string', 'distinct', 'exists:roles,name', Rule::notIn($this->user()->rolesNotAssignable())],
            'department_ids' => ['sometimes', 'array'],
            'department_ids.*' => ['integer', 'exists:departments,id'],
            'org_scope' => ['sometimes', 'array'],
            'org_scope.scope_type' => ['required_with:org_scope', 'in:global,region,country,company,branch'],
            'org_scope.scope_id' => ['nullable', 'integer'],
        ];
    }
}
