<?php

namespace App\Modules\TallySync\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Hr\Models\Employee;
use App\Modules\TallySync\Models\TallyEmployeeLedger;
use App\Modules\TallySync\Services\TallyEmployeeLedgerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * An employee's Tally ledgers (loan, end of service, salary payable) and
 * their balances, on the employee's HR page. The employee is found through
 * the org scope, so only someone who can see them sees their ledgers.
 */
class EmployeeTallyLedgerController extends Controller
{
    public function __construct(private readonly TallyEmployeeLedgerService $ledgers) {}

    public function index(Request $request, Employee $employee): JsonResponse
    {
        abort_unless($request->user()->can('employees.view'), 403);

        return response()->json(['data' => $this->ledgers->forEmployee($employee)]);
    }

    /**
     * Employee ledgers no employee holds yet, to pick one to link.
     */
    public function unlinked(Request $request, Employee $employee): JsonResponse
    {
        abort_unless($request->user()->can('employees.edit'), 403);

        return response()->json(['data' => $this->ledgers->unlinked()]);
    }

    public function store(Request $request, Employee $employee): JsonResponse
    {
        abort_unless($request->user()->can('employees.edit'), 403);

        $data = $request->validate(['tally_guid' => ['required', 'string', 'max:255']]);

        if (! $this->ledgers->isEmployeeLedger($data['tally_guid'])) {
            throw ValidationException::withMessages(['tally_guid' => 'This is not one of the Tally employee ledgers.']);
        }

        $link = TallyEmployeeLedger::query()->firstOrNew(['tally_guid' => $data['tally_guid']]);

        if ($link->employee_id !== null && $link->employee_id !== $employee->id) {
            throw ValidationException::withMessages(['tally_guid' => 'This ledger is already linked to another employee.']);
        }

        $link->fill(['employee_id' => $employee->id, 'linked_by_hand' => true])->save();

        return response()->json(['data' => $this->ledgers->forEmployee($employee)], 201);
    }

    /**
     * Unlinks a ledger and remembers that, so the name matching leaves it be.
     */
    public function destroy(Request $request, Employee $employee, string $tallyGuid): JsonResponse
    {
        abort_unless($request->user()->can('employees.edit'), 403);

        $link = TallyEmployeeLedger::query()
            ->where('tally_guid', $tallyGuid)
            ->where('employee_id', $employee->id)
            ->firstOrFail();

        $link->update(['employee_id' => null, 'linked_by_hand' => true]);

        return response()->json(['data' => $this->ledgers->forEmployee($employee)]);
    }
}
