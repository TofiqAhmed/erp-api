<?php

namespace App\Modules\Hr\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Access\Concerns\OrgScope;
use App\Modules\Access\Services\ScopeResolver;
use App\Modules\Hr\Models\Employee;
use App\Modules\Hr\Models\Leave;
use App\Modules\Hr\Models\LeavePolicy;
use App\Modules\Hr\Services\Entitlements;
use App\Modules\Hr\Services\LeaveNotifications;
use App\Modules\Hr\Services\LeaveService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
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
        private readonly LeaveNotifications $notifications,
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

        // Air tickets are decided by whoever approves, not asked for here.
        $rules = Arr::except(LeaveService::rules(), ['ticket_type', 'ticket_attachment', ...LeaveService::TICKET_DETAILS]);
        // Only sickness and emergencies can be reported after they started.
        if (! in_array($request->input('type'), ['sick', 'emergency'], true)) {
            $rules['start_date'][] = 'after_or_equal:today';
        }
        $leave = $this->leaves->create($employee, $request->validate($rules), 'pending', $request->user());
        $this->notifications->requested($leave);

        return response()->json(['message' => 'Leave request sent.'], 201);
    }

    /**
     * Changes to one's own request, until it is decided on.
     */
    public function edit(Request $request, Leave $leave): JsonResponse
    {
        abort_unless($leave->employee_id === $this->ownEmployee($request)?->id, 404);
        abort_unless($leave->status === 'pending', 422, 'Only a pending request can be changed.');

        $rules = Arr::except(LeaveService::rules(), ['ticket_type', 'ticket_attachment', ...LeaveService::TICKET_DETAILS]);
        // A first day that has passed while waiting may stay, but not be newly chosen.
        if (! in_array($request->input('type'), ['sick', 'emergency'], true)
            && $request->input('start_date') !== $leave->start_date->format('Y-m-d')) {
            $rules['start_date'][] = 'after_or_equal:today';
        }
        $this->leaves->update($leave, $request->validate($rules));
        $this->notifications->changed($leave);

        return response()->json(['message' => 'Request updated.']);
    }

    public function withdraw(Request $request, Leave $leave): JsonResponse
    {
        abort_unless($leave->employee_id === $this->ownEmployee($request)?->id, 404);
        abort_unless($leave->status === 'pending', 422, 'Only a pending request can be cancelled. Ask HR to cancel an approved leave.');

        $this->leaves->cancel($leave, $request->user(), 'Cancelled by the employee.');
        $this->notifications->withdrawn($leave);

        return response()->json(['message' => 'Request cancelled.']);
    }

    public function index(Request $request): JsonResponse
    {
        $this->authorizeViewing($request, ['leaves.view-requests', 'leaves.approve', 'leaves.record-leave']);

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

    /**
     * One request with what is needed to decide on it: who is asking and what
     * it does to their balance.
     */
    public function show(Request $request, Leave $leave): JsonResponse
    {
        $this->authorizeViewing($request, ['leaves.view-requests', 'leaves.approve', 'leaves.record-leave']);
        // Not found when the employee is in a branch this person cannot see.
        $employee = Employee::query()->with('branch:id,name')->findOrFail($leave->employee_id);
        $entitlements = $this->entitlements->for($employee);

        $comesOffBalance = in_array($leave->type, Leave::FROM_BALANCE, true)
            && in_array($leave->status, Leave::OPEN_STATUSES, true)
            && ($employee->leave_opening_date === null || $leave->start_date->greaterThanOrEqualTo($employee->leave_opening_date));

        return response()->json(['data' => [
            'leave' => $this->present($leave->load('decidedBy:id,name')),
            'employee' => [
                ...$employee->only(['id', 'name', 'employee_code', 'job_title', 'department', 'nationality', 'phone', 'email', 'iqama_number']),
                'branch' => $employee->branch?->name,
                'has_photo' => $employee->photo_path !== null,
                'joining_date' => $employee->joining_date->format('Y-m-d'),
                'iqama_expiry_date' => $employee->iqama_expiry_date?->format('Y-m-d'),
                'service_years' => $entitlements['service_years'],
            ],
            'balance' => $entitlements['leave'],
            'from_balance_days' => $comesOffBalance ? $leave->paid_days : 0,
        ]]);
    }

    public function balances(Request $request): JsonResponse
    {
        $this->authorizeViewing($request, ['leaves.view-balances', 'leaves.edit-balances', 'leaves.record-leave', 'leaves.view-rules', 'leaves.edit-rules']);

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
                    ...Arr::only($entitlements = $this->entitlements->for($employee), ['working_days']),
                    'leave' => $entitlements['leave'],
                ];
            })->values()]);
    }

    public function approve(Request $request, Leave $leave): JsonResponse
    {
        $this->authorizeDeciding($request, $leave);
        $this->requireUnchanged($request, $leave);
        $data = $request->validate([
            'paid_days' => ['nullable', 'integer', 'min:0'],
            'decision_note' => ['nullable', 'string', 'max:500'],
            ...Arr::only(LeaveService::rules(), ['ticket_type', 'ticket_attachment', ...LeaveService::TICKET_DETAILS]),
            'visa_attachment' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp,doc,docx', 'max:10240'],
        ]);

        $paid = isset($data['paid_days']) ? (int) $data['paid_days'] : null;
        $this->leaves->approve($leave, $request->user(), $paid, $data['decision_note'] ?? null, $data['ticket_type'] ?? null, $data['ticket_attachment'] ?? null, $data['visa_attachment'] ?? null, Arr::only($data, LeaveService::TICKET_DETAILS));
        $this->notifications->approved($leave);

        return response()->json(['message' => 'Leave approved.']);
    }

    public function reject(Request $request, Leave $leave): JsonResponse
    {
        $this->authorizeDeciding($request, $leave);
        $this->requireUnchanged($request, $leave);
        $data = $request->validate(['decision_note' => ['required', 'string', 'max:500']]);

        $this->leaves->reject($leave, $request->user(), $data['decision_note']);
        $this->notifications->rejected($leave);

        return response()->json(['message' => 'Leave rejected.']);
    }

    public function cancel(Request $request, Leave $leave): JsonResponse
    {
        $this->authorizeDeciding($request, $leave);
        $data = $request->validate(['decision_note' => ['nullable', 'string', 'max:500']]);

        $this->leaves->cancel($leave, $request->user(), $data['decision_note'] ?? null);
        $this->notifications->cancelled($leave);

        return response()->json(['message' => 'Leave cancelled.']);
    }

    public function shorten(Request $request, Leave $leave): JsonResponse
    {
        $this->authorizeDeciding($request, $leave);
        $data = $request->validate(['end_date' => ['required', 'date']]);

        $this->leaves->shorten($leave, Carbon::parse($data['end_date'])->startOfDay());
        $this->notifications->shortened($leave);

        return response()->json(['message' => 'Return date saved.']);
    }

    public function attachment(Request $request, Leave $leave): StreamedResponse
    {
        if ($leave->employee_id !== $this->ownEmployee($request)?->id) {
            $this->authorizeViewing($request, ['leaves.view-requests', 'leaves.approve', 'leaves.record-leave']);
            Employee::query()->findOrFail($leave->employee_id);
        }
        [$path, $name] = match ($request->query('file')) {
            'ticket' => [$leave->ticket_attachment_path, $leave->ticket_attachment_name],
            'visa' => [$leave->visa_attachment_path, $leave->visa_attachment_name],
            default => [$leave->attachment_path, $leave->attachment_name],
        };
        abort_if($path === null, 404);

        return Storage::disk('local')->download($path, $name);
    }

    /**
     * Sets how many paid days someone had on a date, for leave left over from
     * before this system. An empty balance goes back to counting from joining.
     */
    public function setBalance(Request $request, Employee $employee): JsonResponse
    {
        abort_unless($request->user()->can('leaves.edit-balances'), 403);

        $data = $request->validate([
            'balance' => ['nullable', 'integer', 'min:-365', 'max:1000'],
            'as_of' => ['nullable', 'required_with:balance', 'date', 'before_or_equal:today'],
        ]);
        $balance = $data['balance'] ?? null;

        $employee->forceFill([
            'leave_opening_balance' => $balance,
            'leave_opening_date' => $balance === null ? null : $data['as_of'],
        ])->save();
        $this->notifications->balanceChanged($employee);

        return response()->json(['message' => 'Balance saved.']);
    }

    public function policies(Request $request): JsonResponse
    {
        $this->authorizeViewing($request, ['leaves.view-rules', 'leaves.edit-rules']);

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

    /**
     * The employee may edit a pending request while it is open in front of the
     * person deciding, who sends what they saw as "type|first day|last day".
     */
    private function requireUnchanged(Request $request, Leave $leave): void
    {
        $now = implode('|', [$leave->type, $leave->start_date->format('Y-m-d'), $leave->end_date->format('Y-m-d')]);

        if ($request->filled('seen') && $request->input('seen') !== $now) {
            throw ValidationException::withMessages([
                'status' => 'The employee has changed this request. Close this and open it again.',
            ]);
        }
    }

    /**
     * @param  array<int, string>  $permissions  Any one of them is enough.
     */
    private function authorizeViewing(Request $request, array $permissions): void
    {
        abort_unless($request->user()->canAny($permissions), 403);
    }

    private function authorizeDeciding(Request $request, Leave $leave): void
    {
        abort_unless($request->user()->can('leaves.approve'), 403);
        // Not found when the employee is in a branch this person cannot see.
        $employee = Employee::query()->findOrFail($leave->employee_id);
        abort_if($employee->user_id === $request->user()->id, 403, 'Someone else has to decide on your own leave.');
    }

    private function authorizeRules(Request $request, ScopeResolver $scopeResolver): void
    {
        abort_unless(
            $request->user()->can('leaves.edit-rules') && $scopeResolver->trueAccessibleBranchIds($request->user()) === null,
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
            ...$leave->only(['id', 'type', 'status', 'days', 'paid_days', 'unpaid_days', 'note', 'decision_note', 'attachment_name', 'ticket_type', 'ticket_destination', 'ticket_amount', 'ticket_note', 'ticket_attachment_name', 'visa_attachment_name']),
            'ticket_issued_date' => $leave->ticket_issued_date?->format('Y-m-d'),
            'start_date' => $leave->start_date->format('Y-m-d'),
            'end_date' => $leave->end_date->format('Y-m-d'),
            'decided_by' => $leave->decidedBy?->name,
            'requested_on' => $leave->created_at?->format('Y-m-d'),
        ];
    }
}
