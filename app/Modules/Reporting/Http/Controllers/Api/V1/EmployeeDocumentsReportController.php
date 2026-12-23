<?php

namespace App\Modules\Reporting\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Hr\Models\Employee;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

/**
 * Employees' papers and when they expire. It sends only what the report
 * shows, so it can be given to someone who may not open the HR records with
 * their bank accounts and contact details.
 */
class EmployeeDocumentsReportController extends Controller
{
    private const FIELDS = [
        'id', 'employee_code', 'name', 'job_title', 'department', 'status', 'is_saudi',
        'national_id_number', 'national_id_expiry_date', 'iqama_number', 'iqama_expiry_date',
        'passport_number', 'passport_expiry_date', 'health_card_number', 'health_card_expiry_date',
        'driver_id_number', 'driver_id_expiry_date', 'driving_license_number', 'driving_license_expiry_date',
        'contract_type', 'contract_end_date',
    ];

    public function __invoke(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('reports.employee-documents'), 403);

        $employees = Employee::query()->with('branch:id,name')->orderBy('name')->get();

        return response()->json(['data' => $employees->map(fn (Employee $employee): array => [
            ...Arr::only($employee->toArray(), self::FIELDS),
            'branch' => $employee->branch?->only(['id', 'name']),
        ])]);
    }
}
