<?php

namespace App\Modules\Hr\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Hr\Models\Employee;
use App\Modules\Hr\Models\Leave;
use App\Modules\Hr\Services\LeaveNotifications;
use App\Modules\Hr\Services\LeaveService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Leave and air tickets of one employee.
 */
class EmployeeRecordController extends Controller
{
    /**
     * Leave HR enters on someone's behalf: it is approved as it is saved.
     */
    public function storeLeave(Request $request, Employee $employee, LeaveService $leaves, LeaveNotifications $notifications): JsonResponse
    {
        abort_unless($request->user()->can('leaves.record-leave'), 403);

        $data = $request->validate([
            ...LeaveService::rules(),
            'paid_days' => ['nullable', 'integer', 'min:0'],
        ]);
        $paid = isset($data['paid_days']) ? (int) $data['paid_days'] : null;

        $notifications->recorded($leaves->create($employee, $data, 'approved', $request->user(), $paid));

        return response()->json(['message' => 'Saved.'], 201);
    }

    public function storeAirTicket(Request $request, Employee $employee): JsonResponse
    {
        abort_unless($request->user()->can('leaves.record-leave'), 403);

        $data = $request->validate([
            'issued_date' => ['required', 'date'],
            'destination' => ['nullable', 'string', 'max:255'],
            'amount' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $employee->airTickets()->create([...$data, 'created_by' => $request->user()->id]);

        return response()->json(['message' => 'Saved.'], 201);
    }

    /**
     * Removes an entry made by mistake.
     */
    public function destroy(Request $request, Employee $employee, string $type, int $record, LeaveNotifications $notifications): JsonResponse
    {
        abort_unless($request->user()->can('leaves.record-leave'), 403);

        $removed = DB::transaction(function () use ($employee, $type, $record) {
            $relation = match ($type) {
                'leaves' => $employee->leaves(),
                'air-tickets' => $employee->airTickets(),
            };
            $entry = $relation->findOrFail($record);

            $entry->delete();

            return $entry;
        });

        // Only leave that still counted: a rejected or cancelled one changes nothing for them.
        if ($removed instanceof Leave && in_array($removed->status, Leave::OPEN_STATUSES, true)) {
            $notifications->removed($removed);
        }

        return response()->json(status: 204);
    }
}
