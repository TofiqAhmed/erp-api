<?php

namespace App\Modules\Hr\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Hr\Http\Requests\SaveEmployeeRequest;
use App\Modules\Hr\Models\Employee;
use App\Modules\Hr\Models\PayrollItem;
use App\Modules\Hr\Models\PayrollRun;
use App\Modules\Hr\Services\EmployeeAccount;
use App\Modules\Hr\Services\EmployeeCodeGenerator;
use App\Modules\Hr\Services\Entitlements;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class EmployeeController extends Controller
{
    private const MONEY_AND_COUNTS = [
        'housing_allowance', 'transport_allowance', 'other_allowance', 'leave_taken_before', 'tickets_used_before',
    ];

    public function __construct(
        private readonly Entitlements $entitlements,
        private readonly EmployeeAccount $accounts,
        private readonly EmployeeCodeGenerator $codes,
    ) {}

    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('hr.view'), 403);

        $employees = Employee::query()->with(['branch:id,name,code', 'user.roles:id,name'])->orderBy('name')->get();

        return response()->json(['data' => $employees->map(fn (Employee $employee) => $this->present($employee))]);
    }

    /**
     * The code a new employee would get, to fill the form with.
     */
    public function nextCode(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('hr.manage'), 403);

        return response()->json(['data' => ['employee_code' => $this->codes->next()]]);
    }

    public function show(Request $request, Employee $employee): JsonResponse
    {
        abort_unless($request->user()->can('hr.view'), 403);

        return response()->json(['data' => [
            ...$this->present($employee->load(['branch:id,name,code', 'user.roles:id,name'])),
            'salary_adjustments' => $employee->salaryAdjustments()->orderByDesc('effective_date')->orderByDesc('id')->get(),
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

        // After an increment, salary only changes through the history.
        if ((float) $attributes['basic_salary'] !== $employee->basic_salary
            && $employee->salaryAdjustments()->where('type', 'increment')->exists()) {
            throw ValidationException::withMessages([
                'basic_salary' => 'This employee has increments. Add an increment to change the salary.',
            ]);
        }

        // A login that is already linked stays linked, whatever the email says.
        if ($employee->user_id !== null) {
            unset($attributes['user_id']);
        }

        DB::transaction(function () use ($employee, $attributes): void {
            $employee->update($attributes);
            $this->accounts->syncWithStatus($employee->refresh());
        });

        return response()->json(['data' => ['id' => $employee->id]]);
    }

    /**
     * Takes an employee off the HR lists. The record, its documents and past
     * payroll stay in the database; their login stops working.
     */
    public function destroy(Request $request, Employee $employee): JsonResponse
    {
        abort_unless($request->user()->can('hr.manage'), 403);
        abort_if($employee->user_id === $request->user()->id, 422, 'You cannot delete your own employee record.');
        abort_if(
            PayrollItem::query()
                ->where('employee_id', $employee->id)
                ->whereIn('payroll_run_id', PayrollRun::withoutGlobalScopes()->where('status', '!=', 'paid')->select('id'))
                ->exists(),
            422,
            'This employee is on a payroll that is not paid yet. Pay that payroll, or delete it while it is a draft, then try again.'
        );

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
        abort_unless($request->user()->can('hr.manage') && $request->user()->can('create', User::class), 403);

        if ($employee->user_id !== null) {
            throw ValidationException::withMessages(['email' => 'This employee already has a login.']);
        }

        $data = $request->validate([
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email'), Rule::unique('hr_employees', 'email')->ignore($employee)],
            'password' => ['required', 'string', 'min:8', 'max:255'],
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
            'total_salary' => round($employee->basic_salary + $employee->housing_allowance
                + $employee->transport_allowance + $employee->other_allowance, 2),
            ...$this->entitlements->for($employee),
        ];
    }
}
