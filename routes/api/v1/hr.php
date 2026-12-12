<?php

use App\Modules\Hr\Http\Controllers\Api\V1\EmployeeController;
use App\Modules\Hr\Http\Controllers\Api\V1\EmployeeDocumentController;
use App\Modules\Hr\Http\Controllers\Api\V1\EmployeeRecordController;
use App\Modules\Hr\Http\Controllers\Api\V1\HrSettingController;
use App\Modules\Hr\Http\Controllers\Api\V1\LeaveController;
use App\Modules\Hr\Http\Controllers\Api\V1\PayrollController;
use Illuminate\Support\Facades\Route;

Route::middleware('org-auth')->prefix('hr')->group(function (): void {
    Route::get('employees/next-code', [EmployeeController::class, 'nextCode']);
    Route::apiResource('employees', EmployeeController::class);
    Route::post('employees/{employee}/login', [EmployeeController::class, 'storeLogin']);
    Route::post('employees/{employee}/photo', [EmployeeDocumentController::class, 'storePhoto']);
    Route::get('employees/{employee}/photo', [EmployeeDocumentController::class, 'photo']);
    Route::delete('employees/{employee}/photo', [EmployeeDocumentController::class, 'destroyPhoto']);
    Route::post('employees/{employee}/documents', [EmployeeDocumentController::class, 'store']);
    Route::get('employees/{employee}/documents/{document}', [EmployeeDocumentController::class, 'download'])->whereNumber('document');
    Route::delete('employees/{employee}/documents/{document}', [EmployeeDocumentController::class, 'destroy'])->whereNumber('document');
    Route::post('employees/{employee}/salary-adjustments', [EmployeeRecordController::class, 'storeSalaryAdjustment']);
    Route::post('employees/{employee}/leaves', [EmployeeRecordController::class, 'storeLeave']);
    Route::post('employees/{employee}/air-tickets', [EmployeeRecordController::class, 'storeAirTicket']);
    Route::delete('employees/{employee}/{type}/{record}', [EmployeeRecordController::class, 'destroy'])
        ->whereIn('type', ['salary-adjustments', 'leaves', 'air-tickets'])
        ->whereNumber('record');
    Route::apiResource('payroll', PayrollController::class)->parameters(['payroll' => 'run'])->except('update');
    Route::put('payroll/{run}/items/{item}', [PayrollController::class, 'updateItem'])->whereNumber('item');
    Route::post('payroll/{run}/approve', [PayrollController::class, 'approve']);
    Route::post('payroll/{run}/pay', [PayrollController::class, 'pay']);
    Route::get('my-leave', [LeaveController::class, 'mine']);
    Route::post('my-leave', [LeaveController::class, 'request']);
    Route::post('my-leave/{leave}/withdraw', [LeaveController::class, 'withdraw']);
    Route::get('leaves', [LeaveController::class, 'index']);
    Route::get('leaves/{leave}/attachment', [LeaveController::class, 'attachment']);
    Route::post('leaves/{leave}/approve', [LeaveController::class, 'approve']);
    Route::post('leaves/{leave}/reject', [LeaveController::class, 'reject']);
    Route::post('leaves/{leave}/cancel', [LeaveController::class, 'cancel']);
    Route::post('leaves/{leave}/shorten', [LeaveController::class, 'shorten']);
    Route::get('leave-balances', [LeaveController::class, 'balances']);
    Route::get('leave-policies', [LeaveController::class, 'policies']);
    Route::post('leave-policies', [LeaveController::class, 'storePolicy']);
    Route::delete('leave-policies/{policy}', [LeaveController::class, 'destroyPolicy']);
    Route::put('employees/{employee}/leave-balance', [LeaveController::class, 'setBalance']);
    Route::get('settings', [HrSettingController::class, 'show']);
    Route::put('settings', [HrSettingController::class, 'update']);
});
