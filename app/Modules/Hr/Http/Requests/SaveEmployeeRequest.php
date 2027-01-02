<?php

namespace App\Modules\Hr\Http\Requests;

use App\Models\User;
use App\Modules\Access\Services\ScopeResolver;
use App\Modules\Hr\Models\Employee;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class SaveEmployeeRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Creating a login gives someone access to the system, so it needs the
        // same right as adding a user.
        return $this->user()->can($this->route('employee') === null ? 'employees.create' : 'employees.edit')
            && (! $this->boolean('create_login') || $this->user()->can('create', User::class));
    }

    /**
     * An IBAN is often typed in groups of four; it is stored without spaces.
     */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('iban'))) {
            $this->merge(['iban' => strtoupper(str_replace(' ', '', $this->input('iban'))) ?: null]);
        }
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $employee = $this->route('employee');
        $branchIds = app(ScopeResolver::class)->accessibleBranchIds($this->user());
        $status = $this->input('status');
        $createLogin = $this->boolean('create_login') && $employee === null;

        return [
            'branch_id' => ['required', 'integer', 'exists:branches,id', Rule::when($branchIds !== null, [Rule::in($branchIds ?? [])])],
            // A new employee may leave the code out: the next one is issued.
            'employee_code' => [Rule::requiredIf($employee !== null), 'nullable', 'string', 'max:50', Rule::unique('hr_employees')->ignore($employee)],
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                Rule::requiredIf($createLogin), 'nullable', 'email', 'max:255',
                Rule::unique('hr_employees')->ignore($employee),
                Rule::when($createLogin, [Rule::unique('users', 'email')]),
            ],
            'phone' => ['nullable', 'string', 'max:30', 'regex:/^\+?[0-9 ()-]{7,}$/'],
            'country' => ['nullable', 'string', 'size:2', 'alpha:ascii', 'uppercase'],
            'city' => ['nullable', 'string', 'max:100'],
            'address' => ['nullable', 'string', 'max:500'],
            'job_title' => ['nullable', 'string', 'max:255'],
            'is_saudi' => ['required', 'boolean'],
            // A Saudi's nationality is filled in by the controller.
            'nationality' => ['nullable', 'string', 'size:2', 'alpha:ascii', 'uppercase', Rule::when(! $this->boolean('is_saudi'), ['not_in:SA'])],
            'department' => ['nullable', 'string', 'max:100'],
            'blood_group' => ['nullable', Rule::in(Employee::BLOOD_GROUPS)],
            'driver_id_number' => ['nullable', 'string', 'max:30'],
            'driver_id_expiry_date' => ['nullable', 'date'],
            'driving_license_number' => ['nullable', 'string', 'max:30'],
            'driving_license_expiry_date' => ['nullable', 'date'],
            'gender' => ['nullable', Rule::in(Employee::GENDERS)],
            'date_of_birth' => ['nullable', 'date', 'before:today'],
            'contract_type' => ['nullable', Rule::in(Employee::CONTRACT_TYPES)],
            'contract_end_date' => ['nullable', 'date', 'after_or_equal:joining_date'],
            'probation_end_date' => ['nullable', 'date', 'after_or_equal:joining_date'],
            'health_card_number' => ['nullable', 'string', 'max:30'],
            'health_card_expiry_date' => ['nullable', 'date'],
            'bank_name' => ['nullable', 'string', 'max:100'],
            'bank_account_title' => ['nullable', 'string', 'max:255'],
            'bank_account_number' => ['nullable', 'string', 'max:34', 'regex:/^[A-Za-z0-9 -]+$/'],
            'bank_branch_code' => ['nullable', 'string', 'max:20', 'regex:/^[A-Za-z0-9 -]+$/'],
            // No format check: staff may bank outside Saudi Arabia.
            'iban' => ['nullable', 'string', 'max:34'],
            'emergency_contact_name' => ['nullable', 'string', 'max:255'],
            'emergency_contact_relation' => ['nullable', 'string', 'max:50'],
            'emergency_contact_phone' => ['nullable', 'string', 'max:30', 'regex:/^\+?[0-9 ()-]{7,}$/'],
            'national_id_number' => ['nullable', 'string', 'max:30'],
            'national_id_expiry_date' => ['nullable', 'date'],
            'iqama_number' => ['nullable', 'string', 'max:30'],
            'iqama_expiry_date' => ['nullable', 'date'],
            'passport_number' => ['nullable', 'string', 'max:30'],
            'passport_expiry_date' => ['nullable', 'date'],
            'status' => ['nullable', Rule::in(Employee::STATUSES)],
            'joining_date' => ['required', 'date'],
            // Not typed in the form: marking someone Resigned sets it to today.
            // If sent, a working (or on-leave) employee can only have a day ahead.
            'end_date' => [
                'nullable', 'date', 'after_or_equal:joining_date',
                Rule::when(in_array($status, ['active', 'on_leave'], true), ['after:today']),
            ],
            'create_login' => ['sometimes', 'boolean'],
            'password' => [Rule::requiredIf($createLogin), 'nullable', 'string', 'max:255', Password::min(8)->letters()->numbers()],
            'role' => [Rule::requiredIf($createLogin), 'nullable', 'string', 'exists:roles,name', Rule::notIn($this->user()->rolesNotAssignable())],
            // Always filled in by the form; left as it is when not sent.
            'basic_salary' => ['sometimes', 'required', 'numeric', 'min:0', 'max:9999999999'],
            'housing_allowance' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'transport_allowance' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'other_allowance' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'leave_taken_before' => ['nullable', 'integer', 'min:0', 'max:2000'],
            'tickets_used_before' => ['nullable', 'integer', 'min:0', 'max:100'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'branch_id.in' => 'You can only add employees to your own branches.',
            'end_date.after' => 'Only a resigned employee can have an end date that has already passed. Change the status to Resigned.',
            'employee_code.unique' => 'This employee code is already used by another employee.',
            'email.required' => 'An email is needed to create a login.',
            'email.unique' => Employee::withoutGlobalScopes()->whereNotNull('deleted_at')->where('email', $this->input('email'))->exists()
                ? 'This email belongs to a deleted employee.'
                : 'This email is already used.',
            'phone.regex' => 'Enter a valid contact number.',
            'emergency_contact_phone.regex' => 'Enter a valid contact number.',
            'bank_account_number.regex' => 'Use only letters, numbers, spaces and dashes.',
            'bank_branch_code.regex' => 'Use only letters, numbers, spaces and dashes.',
            'nationality.not_in' => 'Choose Saudi above for a Saudi national.',
        ];
    }
}
