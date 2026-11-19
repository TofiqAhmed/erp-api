<?php

use App\Modules\Inventory\Http\Controllers\Api\V1\StockBatchController;
use App\Modules\Inventory\Http\Controllers\Api\V1\WarehouseController;
use Illuminate\Support\Facades\Route;

Route::middleware('org-auth')->group(function (): void {
    Route::get('warehouses', [WarehouseController::class, 'index']);
    Route::post('warehouses', [WarehouseController::class, 'store']);

    Route::get('stock-batches', [StockBatchController::class, 'index']);
});
