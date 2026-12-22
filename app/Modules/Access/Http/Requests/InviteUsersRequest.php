<?php

namespace App\Modules\Access\Http\Requests;

use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class InviteUsersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('create', User::class);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'emails' => ['required', 'array', 'min:1', 'max:20'],
            // Someone who hasn't accepted yet may be invited again.
            'emails.*' => ['required', 'email', 'max:255', 'distinct:ignore_case', Rule::unique('users', 'email')->whereNull('invited_at')],
            'note' => ['nullable', 'string', 'max:1000'],
            // One role or several; 'role' is the older single-role form.
            'role' => ['required_without:roles', 'nullable', 'string', 'exists:roles,name', Rule::notIn($this->user()->rolesNotAssignable())],
            'roles' => ['required_without:role', 'array', 'min:1', 'max:20'],
            'roles.*' => ['string', 'distinct', 'exists:roles,name', Rule::notIn($this->user()->rolesNotAssignable())],
            'company_id' => ['nullable', 'integer', 'exists:companies,id'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'org_scope' => ['required', 'array'],
            'org_scope.scope_type' => ['required', 'in:global,region,country,company,branch'],
            'org_scope.scope_id' => ['nullable', 'integer'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'emails.*.unique' => ':input already has an account.',
            'emails.*.email' => ':input is not a valid email address.',
        ];
    }
}
