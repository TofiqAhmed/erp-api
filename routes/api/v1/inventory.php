<?php

use App\Modules\Inventory\Http\Controllers\Api\V1\BranchClosedDayController;
use App\Modules\Inventory\Http\Controllers\Api\V1\SaleImportController;
use App\Modules\Inventory\Http\Controllers\Api\V1\StockBatchController;
use App\Modules\Inventory\Http\Controllers\Api\V1\StockProductController;
use App\Modules\Inventory\Http\Controllers\Api\V1\StockSummaryImportController;
use App\Modules\Inventory\Http\Controllers\Api\V1\WarehouseController;
use Illuminate\Support\Facades\Route;

Route::middleware('org-auth')->group(function (): void {
    Route::get('warehouses', [WarehouseController::class, 'index']);
    Route::post('warehouses', [WarehouseController::class, 'store']);

    Route::get('stock-batches', [StockBatchController::class, 'index']);
    Route::get('stock-products', [StockProductController::class, 'index']);

    Route::get('stock-summary-imports', [StockSummaryImportController::class, 'index']);
    Route::get('stock-summary-imports/sample', [StockSummaryImportController::class, 'sample']);
    Route::post('stock-summary-imports', [StockSummaryImportController::class, 'import']);

    Route::get('sales', [SaleImportController::class, 'index']);
    Route::get('sales/import/sample', [SaleImportController::class, 'sample']);
    Route::post('sales/import', [SaleImportController::class, 'import']);
    Route::post('sales/closed-days', [BranchClosedDayController::class, 'store']);
    Route::delete('sales/closed-days/{closedDay}', [BranchClosedDayController::class, 'destroy']);
    Route::get('sales/{saleImport}', [SaleImportController::class, 'show']);
    Route::delete('sales/{saleImport}', [SaleImportController::class, 'destroy']);
});
