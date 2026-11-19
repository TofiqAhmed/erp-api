<?php

use App\Modules\ImportExport\Http\Controllers\Api\V1\ShipmentController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:sanctum')->group(function (): void {
    Route::apiResource('shipments', ShipmentController::class);
    Route::post('shipments/{shipment}/containers/{container}/offload', [ShipmentController::class, 'offloadContainer']);
    Route::post('shipments/{shipment}/receive', [ShipmentController::class, 'receiveStock']);
});
