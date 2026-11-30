<?php

use App\Modules\Procurement\Http\Controllers\Api\V1\ProductCategoryController;
use App\Modules\Procurement\Http\Controllers\Api\V1\ProductController;
use App\Modules\Procurement\Http\Controllers\Api\V1\PurchaseOrderController;
use App\Modules\Procurement\Http\Controllers\Api\V1\PurchaseOrderDocumentController;
use App\Modules\Procurement\Http\Controllers\Api\V1\SupplierController;
use App\Modules\Procurement\Http\Controllers\Api\V1\SupplierItemController;
use App\Modules\Procurement\Http\Controllers\Api\V1\UnitOfMeasureController;
use Illuminate\Support\Facades\Route;

Route::middleware('org-auth')->group(function (): void {
    Route::get('product-categories', [ProductCategoryController::class, 'index']);
    Route::post('product-categories', [ProductCategoryController::class, 'store']);
    Route::put('product-categories/{productCategory}', [ProductCategoryController::class, 'update']);
    Route::delete('product-categories/{productCategory}', [ProductCategoryController::class, 'destroy']);

    Route::get('units-of-measure', [UnitOfMeasureController::class, 'index']);
    Route::post('units-of-measure', [UnitOfMeasureController::class, 'store']);

    Route::post('products/import', [ProductController::class, 'import']);
    Route::get('products/import/sample', [ProductController::class, 'importSample']);
    Route::get('products/ids', [ProductController::class, 'ids']);
    Route::post('products/assign-category', [ProductController::class, 'assignCategory']);
    Route::apiResource('products', ProductController::class);
    Route::apiResource('suppliers', SupplierController::class);

    Route::get('supplier-items', [SupplierItemController::class, 'index']);
    Route::post('supplier-items', [SupplierItemController::class, 'store']);

    Route::apiResource('purchase-orders', PurchaseOrderController::class);
    Route::post('purchase-orders/{purchase_order}/submit', [PurchaseOrderController::class, 'submit']);
    Route::post('purchase-orders/{purchase_order}/approve', [PurchaseOrderController::class, 'approve']);
    Route::post('purchase-orders/{purchase_order}/reject', [PurchaseOrderController::class, 'reject']);
    Route::put('purchase-orders/{purchase_order}/tally-invoice-number', [PurchaseOrderController::class, 'updateTallyInvoiceNumber']);
    Route::post('purchase-orders/{purchase_order}/charge-revisions', [PurchaseOrderController::class, 'reviseCharges']);
    Route::post('purchase-orders/{purchase_order}/documents', [PurchaseOrderDocumentController::class, 'store']);
    Route::delete('purchase-orders/{purchase_order}/documents/{document}', [PurchaseOrderDocumentController::class, 'destroy']);
});
