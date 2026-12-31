<?php

use App\Modules\Sales\Http\Controllers\Api\V1\SalesAreaAssignmentController;
use App\Modules\Sales\Http\Controllers\Api\V1\SalesAreaCustomerController;
use App\Modules\Sales\Http\Controllers\Api\V1\SalesZoneController;
use Illuminate\Support\Facades\Route;

Route::middleware('org-auth')->group(function (): void {
    Route::get('sales-zones', [SalesZoneController::class, 'index']);
    Route::post('sales-zones', [SalesZoneController::class, 'store']);
    Route::put('sales-zones/{zone}', [SalesZoneController::class, 'update'])->whereNumber('zone');
    Route::delete('sales-zones/{zone}', [SalesZoneController::class, 'destroy'])->whereNumber('zone');

    Route::post('sales-areas', [SalesZoneController::class, 'storeArea']);
    Route::post('sales-areas/zone', [SalesZoneController::class, 'zoneAreas']);
    Route::put('sales-areas/{area}', [SalesZoneController::class, 'updateArea'])->whereNumber('area');
    Route::delete('sales-areas/{area}', [SalesZoneController::class, 'destroyArea'])->whereNumber('area');

    Route::get('sales-areas/customers', [SalesAreaCustomerController::class, 'index']);
    Route::post('sales-areas/customers', [SalesAreaCustomerController::class, 'store']);

    Route::get('sales-areas/assignments', [SalesAreaAssignmentController::class, 'index']);
    Route::post('sales-areas/assignments', [SalesAreaAssignmentController::class, 'store']);
    Route::post('sales-areas/covers', [SalesAreaAssignmentController::class, 'cover']);
    Route::get('sales-areas/covers/{cover}/recovery', [SalesAreaAssignmentController::class, 'recovery'])->whereNumber('cover');
    Route::delete('sales-areas/covers/{cover}', [SalesAreaAssignmentController::class, 'destroyCover'])->whereNumber('cover');
    Route::post('sales-areas/covers/{cover}/end', [SalesAreaAssignmentController::class, 'endCover'])->whereNumber('cover');
});
