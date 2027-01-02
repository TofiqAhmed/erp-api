<?php

namespace App\Modules\Hr\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Access\Services\ScopeResolver;
use App\Modules\Hr\Http\Requests\SaveEmployeeRequest;
use App\Modules\Hr\Models\Employee;
use App\Modules\Hr\Services\EmployeeAccount;
use App\Modules\Hr\Services\EmployeeCodeGenerator;
use App\Modules\Hr\Services\Entitlements;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class EmployeeController extends Controller
{
    private const MONEY_AND_COUNTS = [
        'leave_taken_before', 'tickets_used_before',
    ];

    public function __construct(
        private readonly Entitlements $entitlements,
        private readonly EmployeeAccount $accounts,
        private readonly EmployeeCodeGenerator $codes,
    ) {}

    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('employees.view'), 403);

        $employees = Employee::query()->with(['branch:id,name,code', 'user.roles:id,name'])->orderBy('name')->get();

        // An account with the same email counts too, even if it was never linked.
        $accountEmails = User::query()->whereIn('email', $employees->pluck('email')->filter())->pluck('email')
            ->map(fn (string $email) => mb_strtolower($email))->flip();

        return response()->json(['data' => $employees->map(fn (Employee $employee) => [
            ...$this->present($employee),
            'has_account' => $employee->user_id !== null
                || ($employee->email !== null && $accountEmails->has(mb_strtolower($employee->email))),
        ])]);
    }

    /**
     * The code a new employee would get, to fill the form with.
     */
    public function nextCode(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('employees.create'), 403);

        return response()->json(['data' => ['employee_code' => $this->codes->next()]]);
    }

    /**
     * Login accounts that have no employee record yet, to add one for them.
     */
    public function linkableUsers(Request $request, ScopeResolver $scopeResolver): JsonResponse
    {
        abort_unless($request->user()->canAny(['employees.create', 'employees.edit']), 403);

        $branchIds = $scopeResolver->accessibleBranchIds($request->user());
        // Deleted employees count too: their account and email stay theirs.
        // The employee being edited doesn't hold their own email against them.
        $employees = Employee::withoutGlobalScopes()->whereKeyNot($request->integer('employee_id'));
        $hidden = $request->user()->rolesNotAssignable();

        $users = User::query()
            ->whereNotIn('id', (clone $employees)->whereNotNull('user_id')->select('user_id'))
            ->whereNotIn('email', (clone $employees)->whereNotNull('email')->select('email'))
            ->when($branchIds !== null, fn ($query) => $query->whereIn('branch_id', $branchIds))
            ->when($hidden !== [], fn ($query) => $query->whereDoesntHave('roles', fn ($roles) => $roles->whereIn('name', $hidden)))
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'branch_id']);

        return response()->json(['data' => $users]);
    }

    public function show(Request $request, Employee $employee): JsonResponse
    {
        abort_unless($request->user()->can('employees.view'), 403);

        return response()->json(['data' => [
            ...$this->present($employee->load(['branch:id,name,code', 'user.roles:id,name'])),
            'leaves' => $employee->leaves()->orderByDesc('start_date')->get(),
            'air_tickets' => $employee->airTickets()->orderByDesc('issued_date')->get(),
            'documents' => $employee->documents()->with('uploadedBy:id,name')->latest('id')->get()->map(fn ($document) => [
                'id' => $document->id,
                'category' => $document->category,
                'original_name' => $document->original_name,
                'mime_type' => $document->mime_type,
                'size' => $document->size,
                'uploaded_by' => $document->uploadedBy?->name,
                'created_at' => $document->created_at,
            ]),
        ]]);
    }

    public function store(SaveEmployeeRequest $request): JsonResponse
    {
        $data = $request->validated();

        $issueCode = empty($data['employee_code']);
        $attempt = 0;

        // Two people adding at once can be handed the same code: the second
        // one simply takes the next.
        do {
            try {
                $employee = DB::transaction(function () use ($request, $data, $issueCode): Employee {
                    $attributes = $this->attributes($request, null);
                    if ($issueCode) {
                        $attributes['employee_code'] = $this->codes->next();
                    }

                    $employee = Employee::create($attributes);

                    if ($request->boolean('create_login')) {
                        $this->accounts->create($employee, $data['email'], $data['password'], $data['role']);
                    } elseif ($employee->user !== null) {
                        // An existing account: off if the employee isn't active.
                        $this->accounts->link($employee, $employee->user);
                    }

                    return $employee;
                });

                break;
            } catch (UniqueConstraintViolationException $exception) {
                if (! $issueCode || ++$attempt >= 5) {
                    throw $exception;
                }
            }
        } while (true);

        return response()->json(['data' => ['id' => $employee->id]], 201);
    }

    public function update(SaveEmployeeRequest $request, Employee $employee): JsonResponse
    {
        $attributes = $this->attributes($request, $employee);

        // A login that is already linked stays linked, whatever the email says.
        if ($employee->user_id !== null) {
            unset($attributes['user_id']);
        }

        $wasUnlinked = $employee->user_id === null;

        DB::transaction(function () use ($employee, $attributes, $wasUnlinked): void {
            $employee->update($attributes);
            $employee->refresh();

            // A newly linked account is never switched back on by linking it.
            if ($wasUnlinked && $employee->user !== null) {
                $this->accounts->link($employee, $employee->user);
            } else {
                $this->accounts->syncWithStatus($employee);
            }
        });

        return response()->json(['data' => ['id' => $employee->id]]);
    }

    /**
     * Takes an employee off the HR lists. The record, its documents and
     * leave stay in the database; their login stops working.
     */
    public function destroy(Request $request, Employee $employee): JsonResponse
    {
        abort_unless($request->user()->can('employees.delete'), 403);
        abort_if($employee->user_id === $request->user()->id, 422, 'You cannot delete your own employee record.');

        DB::transaction(function () use ($employee): void {
            $this->accounts->disable($employee);
            $employee->delete();
        });

        return response()->json(status: 204);
    }

    /**
     * Gives an employee who has none a login account.
     */
    public function storeLogin(Request $request, Employee $employee): JsonResponse
    {
        abort_unless($request->user()->can('employees.edit') && $request->user()->can('create', User::class), 403);

        if ($employee->user_id !== null) {
            throw ValidationException::withMessages(['email' => 'This employee already has a login.']);
        }

        $data = $request->validate([
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email'), Rule::unique('hr_employees', 'email')->ignore($employee)],
            'password' => ['required', 'string', 'max:255', Password::min(8)->letters()->numbers()],
            'role' => ['required', 'string', 'exists:roles,name', Rule::notIn($request->user()->rolesNotAssignable())],
        ]);

        $this->accounts->create($employee, $data['email'], $data['password'], $data['role']);

        return response()->json(['message' => 'Login created.'], 201);
    }

    /**
     * An employee with the same email as a login account is linked to it.
     *
     * @return array<string, mixed>
     */
    private function attributes(SaveEmployeeRequest $request, ?Employee $employee): array
    {
        $data = Arr::except($request->validated(), ['create_login', 'password', 'role']);

        foreach (self::MONEY_AND_COUNTS as $field) {
            $data[$field] ??= 0;
        }

        // An allowance left empty is none.
        foreach (['housing_allowance', 'transport_allowance', 'other_allowance'] as $field) {
            if (array_key_exists($field, $data)) {
                $data[$field] ??= 0;
            }
        }

        // A new employee starts active; an update that leaves it out keeps it.
        if (empty($data['status'])) {
            unset($data['status']);

            if ($employee === null) {
                $data['status'] = 'active';
            }
        }

        // Only a Saudi has a National ID.
        if ($request->boolean('is_saudi')) {
            $data['nationality'] = 'SA';
        } else {
            $data['national_id_number'] = null;
            $data['national_id_expiry_date'] = null;
        }

        if (($data['contract_type'] ?? null) === 'unlimited') {
            $data['contract_end_date'] = null;
        }

        // The last working day is not typed in: resigning stamps today, and
        // coming back to work clears it.
        if (($data['status'] ?? null) === 'resigned') {
            $kept = $data['end_date'] ?? $employee?->end_date?->toDateString();
            $data['end_date'] = $kept !== null && $kept <= today()->toDateString() ? $kept : today()->toDateString();
        } elseif ($employee?->status === 'resigned' && empty($data['end_date'])) {
            $data['end_date'] = null;
        }

        $data['user_id'] = empty($data['email']) ? null : User::where('email', $data['email'])->value('id');

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function present(Employee $employee): array
    {
        return [
            ...collect($employee->attributesToArray())->except('photo_path')->all(),
            'has_photo' => $employee->photo_path !== null,
            'branch' => $employee->branch,
            'login' => $employee->user === null ? null : [
                'id' => $employee->user->id,
                'email' => $employee->user->email,
                'is_active' => $employee->user->is_active,
                'role' => $employee->user->roles->first()?->name,
            ],
            'iqama_days_left' => $employee->iqama_expiry_date === null
                ? null
                : (int) today()->diffInDays($employee->iqama_expiry_date, false),
            ...$this->entitlements->for($employee),
        ];
    }
}
