<?php

use App\Modules\Procurement\Http\Controllers\Api\V1\ProductCategoryController;
use App\Modules\Procurement\Http\Controllers\Api\V1\ProductController;
use App\Modules\Procurement\Http\Controllers\Api\V1\PurchaseOrderController;
use App\Modules\Procurement\Http\Controllers\Api\V1\SupplierController;
use App\Modules\Procurement\Http\Controllers\Api\V1\SupplierItemController;
use App\Modules\Procurement\Http\Controllers\Api\V1\UnitOfMeasureController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:sanctum')->group(function (): void {
    Route::get('product-categories', [ProductCategoryController::class, 'index']);
    Route::post('product-categories', [ProductCategoryController::class, 'store']);

    Route::get('units-of-measure', [UnitOfMeasureController::class, 'index']);
    Route::post('units-of-measure', [UnitOfMeasureController::class, 'store']);

    Route::apiResource('products', ProductController::class);
    Route::apiResource('suppliers', SupplierController::class);

    Route::get('supplier-items', [SupplierItemController::class, 'index']);
    Route::post('supplier-items', [SupplierItemController::class, 'store']);

    Route::apiResource('purchase-orders', PurchaseOrderController::class);
    Route::post('purchase-orders/{purchase_order}/submit', [PurchaseOrderController::class, 'submit']);
    Route::post('purchase-orders/{purchase_order}/approve', [PurchaseOrderController::class, 'approve']);
    Route::post('purchase-orders/{purchase_order}/reject', [PurchaseOrderController::class, 'reject']);
});
