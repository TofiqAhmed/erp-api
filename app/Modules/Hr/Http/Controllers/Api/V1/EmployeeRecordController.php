<?php

namespace App\Modules\Hr\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Hr\Models\Employee;
use App\Modules\Hr\Services\Entitlements;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Salary changes, leave and air tickets of one employee.
 */
class EmployeeRecordController extends Controller
{
    public function __construct(private readonly Entitlements $entitlements) {}

    public function storeSalaryAdjustment(Request $request, Employee $employee): JsonResponse
    {
        abort_unless($request->user()->can('hr.manage'), 403);

        $data = $request->validate([
            'type' => ['required', 'in:increment,bonus,incentive'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:9999999999'],
            // An increment changes the salary now, so it can't be dated ahead.
            'effective_date' => ['required', 'date', ...($request->input('type') === 'increment' ? ['before_or_equal:today'] : [])],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        DB::transaction(function () use ($request, $employee, $data): void {
            $locked = Employee::query()->lockForUpdate()->findOrFail($employee->id);
            $isIncrement = $data['type'] === 'increment';

            $locked->salaryAdjustments()->create([
                ...$data,
                'previous_basic_salary' => $isIncrement ? $locked->basic_salary : null,
                'created_by' => $request->user()->id,
            ]);

            if ($isIncrement) {
                $locked->update(['basic_salary' => $locked->basic_salary + $data['amount']]);
            }
        });

        return response()->json(['message' => 'Saved.'], 201);
    }

    public function storeLeave(Request $request, Employee $employee): JsonResponse
    {
        abort_unless($request->user()->can('hr.manage'), 403);

        $data = $request->validate([
            'start_date' => ['required', 'date', 'after_or_equal:'.$employee->joining_date->format('Y-m-d')],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        // Calendar days, both ends included.
        $days = (int) Carbon::parse($data['start_date'])->diffInDays(Carbon::parse($data['end_date'])) + 1;

        DB::transaction(function () use ($request, $employee, $data, $days): void {
            $locked = Employee::query()->lockForUpdate()->findOrFail($employee->id);
            $leave = $this->entitlements->for($locked)['leave'];

            $this->failIf(! $leave['eligible'], 'start_date', (string) $leave['reason']);
            $this->failIf($days > $leave['balance'], 'end_date', "Only {$leave['balance']} day(s) of leave are left.");
            $this->failIf($locked->leaves()
                ->whereDate('start_date', '<=', $data['end_date'])
                ->whereDate('end_date', '>=', $data['start_date'])
                ->exists(), 'start_date', 'This overlaps leave already recorded.');

            $locked->leaves()->create([...$data, 'days' => $days, 'created_by' => $request->user()->id]);
        });

        return response()->json(['message' => 'Saved.'], 201);
    }

    public function storeAirTicket(Request $request, Employee $employee): JsonResponse
    {
        abort_unless($request->user()->can('hr.manage'), 403);

        $data = $request->validate([
            'issued_date' => ['required', 'date'],
            'destination' => ['nullable', 'string', 'max:255'],
            'amount' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        DB::transaction(function () use ($request, $employee, $data): void {
            $locked = Employee::query()->lockForUpdate()->findOrFail($employee->id);
            $ticket = $this->entitlements->for($locked)['ticket'];

            $this->failIf(! $ticket['eligible'], 'issued_date', (string) $ticket['reason']);

            $locked->airTickets()->create([...$data, 'created_by' => $request->user()->id]);
        });

        return response()->json(['message' => 'Saved.'], 201);
    }

    /**
     * Removes an entry made by mistake.
     */
    public function destroy(Request $request, Employee $employee, string $type, int $record): JsonResponse
    {
        abort_unless($request->user()->can('hr.manage'), 403);

        DB::transaction(function () use ($employee, $type, $record): void {
            $relation = match ($type) {
                'salary-adjustments' => $employee->salaryAdjustments(),
                'leaves' => $employee->leaves(),
                'air-tickets' => $employee->airTickets(),
            };
            $entry = $relation->findOrFail($record);

            if ($type === 'salary-adjustments' && $entry->type === 'increment') {
                $latest = (int) $employee->salaryAdjustments()->where('type', 'increment')->max('id');
                $this->failIf($latest !== $entry->id, 'record', 'Only the latest increment can be removed.');
                $employee->update(['basic_salary' => $entry->previous_basic_salary]);
            }

            $entry->delete();
        });

        return response()->json(status: 204);
    }

    private function failIf(bool $condition, string $field, string $message): void
    {
        if ($condition) {
            throw ValidationException::withMessages([$field => $message]);
        }
    }
}
