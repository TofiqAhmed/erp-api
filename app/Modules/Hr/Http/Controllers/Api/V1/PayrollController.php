<?php

namespace App\Modules\Hr\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Access\Services\ScopeResolver;
use App\Modules\Hr\Models\Employee;
use App\Modules\Hr\Models\HrSetting;
use App\Modules\Hr\Models\Leave;
use App\Modules\Hr\Models\PayrollItem;
use App\Modules\Hr\Models\PayrollRun;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Monthly salary sheets, one per branch: draft, then approved, then paid.
 * Nothing is transferred from here; payment is made outside and recorded.
 */
class PayrollController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('hr.view'), 403);

        $runs = PayrollRun::query()->with(['branch:id,name', 'items'])->orderByDesc('month')->orderBy('branch_id')->get();

        return response()->json(['data' => $runs->map(fn (PayrollRun $run) => $this->summary($run))]);
    }

    public function show(Request $request, PayrollRun $run): JsonResponse
    {
        abort_unless($request->user()->can('hr.view'), 403);

        $run->load(['branch:id,name', 'items.employee' => fn ($query) => $query->withoutGlobalScopes()]);

        return response()->json(['data' => [
            ...$this->summary($run),
            'items' => $run->items->map(fn (PayrollItem $item) => [
                ...$item->only(['id', ...PayrollItem::EARNINGS, 'deduction', 'deduction_note']),
                'employee' => $item->employee->only(['id', 'employee_code', 'name', 'job_title']),
                'gross' => $item->gross(),
                'net' => $item->net(),
            ])->sortBy('employee.name')->values(),
        ]]);
    }

    public function store(Request $request, ScopeResolver $scopeResolver): JsonResponse
    {
        abort_unless($request->user()->can('hr.manage'), 403);

        $branchIds = $scopeResolver->accessibleBranchIds($request->user());
        $data = $request->validate([
            'month' => ['required', 'date_format:Y-m'],
            'branch_id' => ['required', 'integer', 'exists:branches,id', Rule::when($branchIds !== null, [Rule::in($branchIds ?? [])])],
        ]);

        $this->failIf(
            PayrollRun::query()->where($data)->exists(),
            'month',
            'Payroll for this branch and month already exists.'
        );

        $start = Carbon::createFromFormat('!Y-m', $data['month']);
        $end = $start->copy()->endOfMonth();

        $employees = Employee::query()
            ->where('branch_id', $data['branch_id'])
            ->whereDate('joining_date', '<=', $end)
            ->where(fn ($query) => $query->whereNull('end_date')->orWhereDate('end_date', '>=', $start))
            ->with(['salaryAdjustments' => fn ($query) => $query
                ->whereDate('effective_date', '>=', $start)
                ->whereDate('effective_date', '<=', $end),
                'leaves' => fn ($query) => $query
                    ->where('status', 'approved')
                    ->where('unpaid_days', '>', 0)
                    ->whereDate('start_date', '<=', $end)
                    ->whereDate('end_date', '>=', $start)])
            ->get();
        $deductUnpaid = HrSetting::current()->deduct_unpaid_leave;

        $this->failIf($employees->isEmpty(), 'branch_id', 'This branch has no employees for that month.');

        $run = DB::transaction(function () use ($request, $data, $employees, $start, $end, $deductUnpaid): PayrollRun {
            $run = PayrollRun::create([...$data, 'status' => 'draft', 'created_by' => $request->user()->id]);

            foreach ($employees as $employee) {
                // A day's pay is a thirtieth of the monthly salary.
                $unpaid = $deductUnpaid
                    ? min(30, $employee->leaves->sum(fn (Leave $leave) => $leave->unpaidDaysBetween($start, $end)))
                    : 0;
                $monthly = $employee->basic_salary + $employee->housing_allowance
                    + $employee->transport_allowance + $employee->other_allowance;

                $run->items()->create([
                    'employee_id' => $employee->id,
                    ...$employee->only(['basic_salary', 'housing_allowance', 'transport_allowance', 'other_allowance']),
                    'bonus' => $employee->salaryAdjustments->where('type', 'bonus')->sum('amount'),
                    'incentive' => $employee->salaryAdjustments->where('type', 'incentive')->sum('amount'),
                    'deduction' => round($monthly / 30 * $unpaid, 2),
                    'deduction_note' => $unpaid > 0 ? "Unpaid leave: {$unpaid} day(s)" : null,
                ]);
            }

            return $run;
        });

        return response()->json(['data' => ['id' => $run->id]], 201);
    }

    public function updateItem(Request $request, PayrollRun $run, int $item): JsonResponse
    {
        abort_unless($request->user()->can('hr.manage'), 403);
        $this->requireStatus($run, 'draft');

        $entry = $run->items()->findOrFail($item);
        $data = $request->validate([
            'deduction' => ['required', 'numeric', 'min:0', 'max:'.$entry->gross()],
            'deduction_note' => ['nullable', 'string', 'max:500', Rule::requiredIf((float) $request->input('deduction') > 0)],
        ]);
        $entry->update($data);

        return response()->json(['message' => 'Saved.']);
    }

    public function approve(Request $request, PayrollRun $run): JsonResponse
    {
        abort_unless($request->user()->can('hr.approve-payroll'), 403);
        $this->requireStatus($run, 'draft');

        $run->update(['status' => 'approved', 'approved_by' => $request->user()->id, 'approved_at' => now()]);

        return response()->json(['message' => 'Approved.']);
    }

    public function pay(Request $request, PayrollRun $run): JsonResponse
    {
        abort_unless($request->user()->can('hr.manage'), 403);
        $this->requireStatus($run, 'approved');

        $data = $request->validate([
            'paid_date' => ['required', 'date', 'before_or_equal:today'],
            'payment_method' => ['required', 'in:bank,cash'],
            'payment_reference' => ['nullable', 'string', 'max:255', 'required_if:payment_method,bank'],
        ]);
        $run->update([...$data, 'status' => 'paid']);

        return response()->json(['message' => 'Marked as paid.']);
    }

    public function destroy(Request $request, PayrollRun $run): JsonResponse
    {
        abort_unless($request->user()->can('hr.manage'), 403);
        $this->requireStatus($run, 'draft');

        $run->delete();

        return response()->json(status: 204);
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(PayrollRun $run): array
    {
        return [
            ...$run->only(['id', 'month', 'status', 'payment_method', 'payment_reference']),
            'paid_date' => $run->paid_date?->format('Y-m-d'),
            'branch' => $run->branch,
            'employees' => $run->items->count(),
            'total_net' => round($run->items->sum(fn (PayrollItem $item) => $item->net()), 2),
        ];
    }

    private function requireStatus(PayrollRun $run, string $status): void
    {
        $this->failIf($run->status !== $status, 'status', "This can only be done while the payroll is {$status}.");
    }

    private function failIf(bool $condition, string $field, string $message): void
    {
        if ($condition) {
            throw ValidationException::withMessages([$field => $message]);
        }
    }
}
