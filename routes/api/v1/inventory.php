<?php

use App\Modules\Inventory\Http\Controllers\Api\V1\StockCountController;
use App\Modules\Inventory\Http\Controllers\Api\V1\TallySaleController;
use App\Modules\Inventory\Http\Controllers\Api\V1\TallyStockController;
use App\Modules\Inventory\Http\Controllers\Api\V1\WarehouseController;
use Illuminate\Support\Facades\Route;

Route::middleware('org-auth')->group(function (): void {
    Route::get('warehouses', [WarehouseController::class, 'index']);
    Route::post('warehouses', [WarehouseController::class, 'store']);

    // Sales and stock come from the Tally vouchers the agent sends; nothing is entered here.
    Route::get('stock', [TallyStockController::class, 'index']);
    Route::get('sales', [TallySaleController::class, 'index']);
    Route::get('sales/{voucher}', [TallySaleController::class, 'show'])->whereNumber('voucher');

    // Physical stock counts, set against the Tally stock at the end of the count date.
    Route::get('stock-counts', [StockCountController::class, 'index']);
    Route::post('stock-counts', [StockCountController::class, 'store']);
    Route::prefix('stock-counts/{stockCount}')->whereNumber('stockCount')->group(function (): void {
        Route::get('/', [StockCountController::class, 'show']);
        Route::delete('/', [StockCountController::class, 'destroy']);
        Route::post('stop', [StockCountController::class, 'stop']);
        Route::post('resume', [StockCountController::class, 'resume']);
        Route::post('recount', [StockCountController::class, 'recount']);
        Route::post('close', [StockCountController::class, 'close']);
        Route::post('cancel', [StockCountController::class, 'cancel']);
        Route::get('items', [StockCountController::class, 'items']);
        Route::get('entries', [StockCountController::class, 'entries']);
        Route::post('entries', [StockCountController::class, 'storeEntry']);
    });
    Route::patch('stock-count-entries/{entry}', [StockCountController::class, 'updateEntry'])->whereNumber('entry');
    Route::delete('stock-count-entries/{entry}', [StockCountController::class, 'destroyEntry'])->whereNumber('entry');
});
