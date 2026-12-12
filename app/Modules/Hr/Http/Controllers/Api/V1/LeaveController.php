<?php

namespace App\Modules\Hr\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Access\Concerns\OrgScope;
use App\Modules\Access\Services\ScopeResolver;
use App\Modules\Hr\Models\Employee;
use App\Modules\Hr\Models\Leave;
use App\Modules\Hr\Models\LeavePolicy;
use App\Modules\Hr\Services\Entitlements;
use App\Modules\Hr\Services\LeaveService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * An employee's own leave requests, the approvals queue, everyone's balances
 * and the rules by designation, role or person.
 */
class LeaveController extends Controller
{
    public function __construct(
        private readonly LeaveService $leaves,
        private readonly Entitlements $entitlements,
    ) {}

    /**
     * The signed-in person's own leave. Null when they are not an employee.
     */
    public function mine(Request $request): JsonResponse
    {
        $employee = $this->ownEmployee($request);

        return response()->json(['data' => $employee === null ? null : [
            'employee' => $employee->only(['id', 'name', 'employee_code', 'job_title', 'gender']),
            'balance' => $this->entitlements->for($employee)['leave'],
            'requests' => $employee->leaves()->with('decidedBy:id,name')->orderByDesc('start_date')->orderByDesc('id')->get()
                ->map(fn (Leave $leave) => $this->present($leave)),
        ]]);
    }

    public function request(Request $request): JsonResponse
    {
        $employee = $this->ownEmployee($request);
        abort_if($employee === null, 403, 'Your login is not linked to an employee record. Ask HR to link it.');

        $rules = LeaveService::rules();
        // Only sickness and emergencies can be reported after they started.
        if (! in_array($request->input('type'), ['sick', 'emergency', 'bereavement'], true)) {
            $rules['start_date'][] = 'after_or_equal:today';
        }
        $this->leaves->create($employee, $request->validate($rules), 'pending', $request->user());

        return response()->json(['message' => 'Leave request sent.'], 201);
    }

    public function withdraw(Request $request, Leave $leave): JsonResponse
    {
        abort_unless($leave->employee_id === $this->ownEmployee($request)?->id, 404);
        abort_unless($leave->status === 'pending', 422, 'Only a pending request can be withdrawn. Ask HR to cancel an approved leave.');

        $this->leaves->cancel($leave, $request->user(), 'Withdrawn by the employee.');

        return response()->json(['message' => 'Request withdrawn.']);
    }

    public function index(Request $request): JsonResponse
    {
        $this->authorizeViewing($request);

        // whereHas keeps to the branches this person can see.
        $leaves = Leave::query()
            ->whereHas('employee')
            ->with(['employee.branch:id,name', 'decidedBy:id,name'])
            ->orderByRaw("case when status = 'pending' then 0 else 1 end")
            ->orderByDesc('start_date')
            ->orderByDesc('id')
            ->get();
        $own = $this->ownEmployee($request)?->id;

        return response()->json(['data' => $leaves->map(fn (Leave $leave) => [
            ...$this->present($leave),
            'employee' => [
                ...$leave->employee->only(['id', 'name', 'employee_code', 'job_title']),
                'branch' => $leave->employee->branch?->name,
            ],
            'is_own' => $leave->employee_id === $own,
        ])]);
    }

    public function balances(Request $request): JsonResponse
    {
        $this->authorizeViewing($request);

        $employees = Employee::query()->with(['branch:id,name', 'leaves', 'user.roles:id,name'])->orderBy('name')->get();

        return response()->json(['data' => $employees
            ->reject(fn (Employee $employee) => $this->entitlements->hasLeft($employee))
            ->map(function (Employee $employee): array {
                $away = $employee->leaves->first(fn (Leave $leave) => $leave->status === 'approved'
                    && today()->betweenIncluded($leave->start_date, $leave->end_date));

                return [
                    ...$employee->only(['id', 'name', 'employee_code', 'job_title', 'gender']),
                    'branch' => $employee->branch?->name,
                    'on_leave_until' => $away?->end_date->format('Y-m-d'),
                    'leave' => $this->entitlements->for($employee)['leave'],
                ];
            })->values()]);
    }

    public function approve(Request $request, Leave $leave): JsonResponse
    {
        $this->authorizeDeciding($request, $leave);
        $data = $request->validate([
            'paid_days' => ['nullable', 'integer', 'min:0'],
            'decision_note' => ['nullable', 'string', 'max:500'],
        ]);

        $paid = isset($data['paid_days']) ? (int) $data['paid_days'] : null;
        $this->leaves->approve($leave, $request->user(), $paid, $data['decision_note'] ?? null);

        return response()->json(['message' => 'Leave approved.']);
    }

    public function reject(Request $request, Leave $leave): JsonResponse
    {
        $this->authorizeDeciding($request, $leave);
        $data = $request->validate(['decision_note' => ['required', 'string', 'max:500']]);

        $this->leaves->reject($leave, $request->user(), $data['decision_note']);

        return response()->json(['message' => 'Leave rejected.']);
    }

    public function cancel(Request $request, Leave $leave): JsonResponse
    {
        $this->authorizeDeciding($request, $leave);
        $data = $request->validate(['decision_note' => ['nullable', 'string', 'max:500']]);

        $this->leaves->cancel($leave, $request->user(), $data['decision_note'] ?? null);

        return response()->json(['message' => 'Leave cancelled.']);
    }

    public function shorten(Request $request, Leave $leave): JsonResponse
    {
        $this->authorizeDeciding($request, $leave);
        $data = $request->validate(['end_date' => ['required', 'date']]);

        $this->leaves->shorten($leave, Carbon::parse($data['end_date'])->startOfDay());

        return response()->json(['message' => 'Return date saved.']);
    }

    public function attachment(Request $request, Leave $leave): StreamedResponse
    {
        if ($leave->employee_id !== $this->ownEmployee($request)?->id) {
            $this->authorizeViewing($request);
            Employee::query()->findOrFail($leave->employee_id);
        }
        abort_if($leave->attachment_path === null, 404);

        return Storage::disk('local')->download($leave->attachment_path, $leave->attachment_name);
    }

    /**
     * Sets how many paid days someone had on a date, for leave left over from
     * before this system. An empty balance goes back to counting from joining.
     */
    public function setBalance(Request $request, Employee $employee): JsonResponse
    {
        abort_unless($request->user()->can('hr.manage'), 403);

        $data = $request->validate([
            'balance' => ['nullable', 'integer', 'min:-365', 'max:1000'],
            'as_of' => ['nullable', 'required_with:balance', 'date', 'before_or_equal:today'],
        ]);
        $balance = $data['balance'] ?? null;

        $employee->forceFill([
            'leave_opening_balance' => $balance,
            'leave_opening_date' => $balance === null ? null : $data['as_of'],
        ])->save();

        return response()->json(['message' => 'Balance saved.']);
    }

    public function policies(Request $request): JsonResponse
    {
        $this->authorizeViewing($request);

        $names = Employee::query()->pluck('name', 'id');

        return response()->json(['data' => LeavePolicy::query()->orderBy('scope')->orderBy('value')->get()
            ->map(fn (LeavePolicy $policy) => [
                ...$policy->only(['id', 'scope', 'value', 'paid_days']),
                'label' => $policy->scope === 'employee' ? ($names[(int) $policy->value] ?? 'Deleted employee') : $policy->value,
            ])]);
    }

    public function storePolicy(Request $request, ScopeResolver $scopeResolver): JsonResponse
    {
        $this->authorizeRules($request, $scopeResolver);

        $data = $request->validate([
            'scope' => ['required', Rule::in(LeavePolicy::SCOPES)],
            'value' => ['required', 'string', 'max:255', ...match ($request->input('scope')) {
                'employee' => [Rule::exists('hr_employees', 'id')],
                'role' => [Rule::exists('roles', 'name')],
                default => [],
            }],
            'paid_days' => ['required', 'integer', 'min:0', 'max:365'],
        ]);

        LeavePolicy::query()->updateOrCreate(
            ['scope' => $data['scope'], 'value' => trim($data['value'])],
            ['paid_days' => $data['paid_days']]
        );

        return response()->json(['message' => 'Rule saved.'], 201);
    }

    public function destroyPolicy(Request $request, ScopeResolver $scopeResolver, LeavePolicy $policy): JsonResponse
    {
        $this->authorizeRules($request, $scopeResolver);

        $policy->delete();

        return response()->json(status: 204);
    }

    private function ownEmployee(Request $request): ?Employee
    {
        return Employee::query()->withoutGlobalScope(OrgScope::class)->where('user_id', $request->user()->id)->first();
    }

    private function authorizeViewing(Request $request): void
    {
        abort_unless($request->user()->can('hr.view') || $request->user()->can('hr.approve-leave'), 403);
    }

    private function authorizeDeciding(Request $request, Leave $leave): void
    {
        abort_unless($request->user()->can('hr.approve-leave'), 403);
        // Not found when the employee is in a branch this person cannot see.
        $employee = Employee::query()->findOrFail($leave->employee_id);
        abort_if($employee->user_id === $request->user()->id, 403, 'Someone else has to decide on your own leave.');
    }

    private function authorizeRules(Request $request, ScopeResolver $scopeResolver): void
    {
        abort_unless(
            $request->user()->can('hr.manage') && $scopeResolver->accessibleBranchIds($request->user()) === null,
            403,
            'Only someone with access to all branches can change these rules.'
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function present(Leave $leave): array
    {
        return [
            ...$leave->only(['id', 'type', 'status', 'days', 'paid_days', 'unpaid_days', 'note', 'decision_note', 'attachment_name']),
            'start_date' => $leave->start_date->format('Y-m-d'),
            'end_date' => $leave->end_date->format('Y-m-d'),
            'decided_by' => $leave->decidedBy?->name,
            'requested_on' => $leave->created_at?->format('Y-m-d'),
        ];
    }
}
