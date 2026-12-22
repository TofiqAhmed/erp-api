<?php

namespace App\Modules\TallySync\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Hr\Models\Employee;
use App\Modules\TallySync\Models\TallyEmployeeLedger;
use App\Modules\TallySync\Services\TallyEmployeeLedgerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * The Tally employees screen: every employee ledger in Tally (loan, end of
 * service, salary payable), who it belongs to and what it stands at, for HR
 * to link to employees in one place. Employees come through the org scope,
 * so a user links only to the employees they can see.
 */
class TallyEmployeeReviewController extends Controller
{
    public function __construct(private readonly TallyEmployeeLedgerService $ledgers) {}

    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('employees.view'), 403);

        return response()->json(['data' => $this->ledgers->review($this->employees())]);
    }

    /**
     * Links ledgers to employees, or marks them as no employee's (employee_id null).
     */
    public function update(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('employees.edit'), 403);

        $data = $request->validate([
            'links' => ['required', 'array', 'min:1', 'max:200'],
            'links.*.tally_guid' => ['required', 'string', 'max:255', 'distinct'],
            'links.*.employee_id' => ['present', 'nullable', 'integer'],
        ]);

        $employees = $this->employees();
        $visible = $employees->pluck('id')->flip();
        $settled = collect($data['links'])->mapWithKeys(fn (array $link): array => [$link['tally_guid'] => $link['employee_id']]);

        foreach ($settled as $guid => $employeeId) {
            if ($employeeId !== null && ! $visible->has($employeeId)) {
                throw ValidationException::withMessages(['links' => 'One of the employees is not one you can see.']);
            }
        }

        $this->guardOthersLinks($settled->keys(), $visible);
        $this->ledgers->settle($settled->all());

        return response()->json(['data' => $this->ledgers->review($employees)]);
    }

    /**
     * Undoes a link or a "not an employee", so the ledger is open again.
     */
    public function destroy(Request $request, string $tallyGuid): JsonResponse
    {
        abort_unless($request->user()->can('employees.edit'), 403);

        $employees = $this->employees();
        $this->guardOthersLinks(collect([$tallyGuid]), $employees->pluck('id')->flip());
        $this->ledgers->reopen($tallyGuid);

        return response()->json(['data' => $this->ledgers->review($employees)]);
    }

    /**
     * @return Collection<int, Employee>
     */
    private function employees(): Collection
    {
        return Employee::query()->orderBy('name')->get(['id', 'name', 'employee_code']);
    }

    /**
     * A ledger linked to an employee the user cannot see stays as it is.
     *
     * @param  Collection<int, string>  $guids
     * @param  Collection<int, int>  $visible  visible employee ids as keys
     */
    private function guardOthersLinks(Collection $guids, Collection $visible): void
    {
        $others = TallyEmployeeLedger::query()->whereIn('tally_guid', $guids)->whereNotNull('employee_id')->pluck('employee_id')
            ->reject(fn (int $employeeId): bool => $visible->has($employeeId));

        if ($others->isNotEmpty()) {
            throw ValidationException::withMessages(['links' => 'A ledger here is linked to an employee you cannot see.']);
        }
    }
}
