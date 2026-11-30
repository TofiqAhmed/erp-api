<?php

use App\Modules\Organization\Http\Controllers\Api\V1\BranchController;
use App\Modules\Organization\Http\Controllers\Api\V1\CurrencyController;
use App\Modules\Organization\Http\Controllers\Api\V1\DepartmentController;
use App\Modules\Organization\Http\Controllers\Api\V1\LookupController;
use Illuminate\Support\Facades\Route;

Route::middleware('org-auth')->group(function (): void {
    Route::get('lookups/regions', [LookupController::class, 'regions']);
    Route::get('lookups/countries', [LookupController::class, 'countries']);
    Route::get('lookups/currencies', [LookupController::class, 'currencies']);
    Route::get('lookups/companies', [LookupController::class, 'companies']);
    Route::get('lookups/my-companies', [LookupController::class, 'myCompanies']);
    Route::get('lookups/my-branches', [LookupController::class, 'myBranches']);

    Route::put('currencies/{currency}', [CurrencyController::class, 'update']);

    Route::apiResource('branches', BranchController::class);
    Route::get('departments', [DepartmentController::class, 'index']);
    Route::post('departments', [DepartmentController::class, 'store']);
});
