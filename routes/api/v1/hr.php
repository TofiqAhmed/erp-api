<?php

use App\Modules\Hr\Http\Controllers\Api\V1\EmployeeController;
use App\Modules\Hr\Http\Controllers\Api\V1\EmployeeRecordController;
use App\Modules\Hr\Http\Controllers\Api\V1\HrSettingController;
use App\Modules\Hr\Http\Controllers\Api\V1\PayrollController;
use Illuminate\Support\Facades\Route;

Route::middleware('org-auth')->prefix('hr')->group(function (): void {
    Route::apiResource('employees', EmployeeController::class)->except('destroy');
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
    Route::get('settings', [HrSettingController::class, 'show']);
    Route::put('settings', [HrSettingController::class, 'update']);
});
