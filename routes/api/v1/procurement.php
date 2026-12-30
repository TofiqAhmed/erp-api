<?php

use App\Modules\Procurement\Http\Controllers\Api\V1\PaymentPlanController;
use App\Modules\Procurement\Http\Controllers\Api\V1\ProductCategoryController;
use App\Modules\Procurement\Http\Controllers\Api\V1\ProductController;
use App\Modules\Procurement\Http\Controllers\Api\V1\PurchaseOrderController;
use App\Modules\Procurement\Http\Controllers\Api\V1\PurchaseOrderDocumentController;
use App\Modules\Procurement\Http\Controllers\Api\V1\PurchaseOrderPaymentController;
use App\Modules\Procurement\Http\Controllers\Api\V1\SupplierController;
use App\Modules\Procurement\Http\Controllers\Api\V1\SupplierItemController;
use App\Modules\Procurement\Http\Controllers\Api\V1\SupplierQuoteController;
use App\Modules\Procurement\Http\Controllers\Api\V1\UnitOfMeasureController;
use Illuminate\Support\Facades\Route;

Route::middleware('org-auth')->group(function (): void {
    // Units, categories and products come from Tally (TallyCatalogSyncService).
    // A unit Tally lacks (such as MT for weights) can still be added here.
    Route::get('product-categories', [ProductCategoryController::class, 'index']);

    Route::get('units-of-measure', [UnitOfMeasureController::class, 'index']);
    Route::post('units-of-measure', [UnitOfMeasureController::class, 'store']);

    Route::apiResource('products', ProductController::class)->only(['index', 'show', 'update']);
    Route::apiResource('suppliers', SupplierController::class)->only(['index', 'show']);

    Route::get('supplier-items', [SupplierItemController::class, 'index']);
    Route::post('supplier-items', [SupplierItemController::class, 'store']);

    Route::get('supplier-quotes', [SupplierQuoteController::class, 'index']);
    Route::get('supplier-quotes/best', [SupplierQuoteController::class, 'best']);
    Route::get('supplier-quotes/compare', [SupplierQuoteController::class, 'compare']);
    Route::post('supplier-quotes', [SupplierQuoteController::class, 'store']);
    Route::get('supplier-quotes/{supplier_quote}', [SupplierQuoteController::class, 'show']);
    Route::put('supplier-quotes/{supplier_quote}', [SupplierQuoteController::class, 'update']);
    Route::delete('supplier-quotes/{supplier_quote}', [SupplierQuoteController::class, 'destroy']);

    Route::apiResource('purchase-orders', PurchaseOrderController::class);
    Route::post('purchase-orders/{purchase_order}/submit', [PurchaseOrderController::class, 'submit']);
    Route::post('purchase-orders/{purchase_order}/approve', [PurchaseOrderController::class, 'approve']);
    Route::post('purchase-orders/{purchase_order}/reject', [PurchaseOrderController::class, 'reject']);
    Route::put('purchase-orders/{purchase_order}/tally-import-number', [PurchaseOrderController::class, 'updateTallyImportNumber']);
    Route::post('purchase-orders/{purchase_order}/charge-revisions', [PurchaseOrderController::class, 'reviseCharges']);
    Route::post('purchase-orders/{purchase_order}/documents', [PurchaseOrderDocumentController::class, 'store']);
    Route::get('purchase-orders/{purchase_order}/documents/{document}', [PurchaseOrderDocumentController::class, 'download']);
    Route::delete('purchase-orders/{purchase_order}/documents/{document}', [PurchaseOrderDocumentController::class, 'destroy']);
    Route::post('purchase-orders/{purchase_order}/payments', [PurchaseOrderPaymentController::class, 'store']);
    Route::delete('purchase-orders/{purchase_order}/payments/{payment}', [PurchaseOrderPaymentController::class, 'destroy']);

    Route::get('payment-plans/orders', [PaymentPlanController::class, 'orders']);
    Route::apiResource('payment-plans', PaymentPlanController::class)->except('show');
});
