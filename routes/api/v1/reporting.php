<?php

use App\Modules\Reporting\Http\Controllers\Api\V1\BranchDashboardController;
use App\Modules\Reporting\Http\Controllers\Api\V1\DashboardController;
use Illuminate\Support\Facades\Route;

Route::middleware('org-auth')->group(function (): void {
    Route::get('dashboard/summary', [DashboardController::class, 'summary']);
    Route::get('dashboard/branch', BranchDashboardController::class);
});
