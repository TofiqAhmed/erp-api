<?php

namespace App\Modules\Hr\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Hr\Http\Requests\SaveEmployeeRequest;
use App\Modules\Hr\Models\Employee;
use App\Modules\Hr\Services\Entitlements;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class EmployeeController extends Controller
{
    private const MONEY_AND_COUNTS = [
        'housing_allowance', 'transport_allowance', 'other_allowance', 'leave_taken_before', 'tickets_used_before',
    ];

    public function __construct(private readonly Entitlements $entitlements) {}

    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('hr.view'), 403);

        $employees = Employee::query()->with('branch:id,name,code')->orderBy('name')->get();

        return response()->json(['data' => $employees->map(fn (Employee $employee) => $this->present($employee))]);
    }

    public function show(Request $request, Employee $employee): JsonResponse
    {
        abort_unless($request->user()->can('hr.view'), 403);

        return response()->json(['data' => [
            ...$this->present($employee->load('branch:id,name,code')),
            'salary_adjustments' => $employee->salaryAdjustments()->orderByDesc('effective_date')->orderByDesc('id')->get(),
            'leaves' => $employee->leaves()->orderByDesc('start_date')->get(),
            'air_tickets' => $employee->airTickets()->orderByDesc('issued_date')->get(),
        ]]);
    }

    public function store(SaveEmployeeRequest $request): JsonResponse
    {
        $employee = Employee::create($this->attributes($request));

        return response()->json(['data' => ['id' => $employee->id]], 201);
    }

    public function update(SaveEmployeeRequest $request, Employee $employee): JsonResponse
    {
        $attributes = $this->attributes($request);

        // After an increment, salary only changes through the history.
        if ((float) $attributes['basic_salary'] !== $employee->basic_salary
            && $employee->salaryAdjustments()->where('type', 'increment')->exists()) {
            throw ValidationException::withMessages([
                'basic_salary' => 'This employee has increments. Add an increment to change the salary.',
            ]);
        }

        $employee->update($attributes);

        return response()->json(['data' => ['id' => $employee->id]]);
    }

    /**
     * An employee with the same email as a login account is linked to it.
     *
     * @return array<string, mixed>
     */
    private function attributes(SaveEmployeeRequest $request): array
    {
        $data = $request->validated();

        foreach (self::MONEY_AND_COUNTS as $field) {
            $data[$field] ??= 0;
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
            ...$employee->attributesToArray(),
            'branch' => $employee->branch,
            'total_salary' => round($employee->basic_salary + $employee->housing_allowance
                + $employee->transport_allowance + $employee->other_allowance, 2),
            ...$this->entitlements->for($employee),
        ];
    }
}
