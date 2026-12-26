<?php

use App\Modules\Reporting\Http\Controllers\Api\V1\BillsPayableReportController;
use App\Modules\Reporting\Http\Controllers\Api\V1\BranchDashboardController;
use App\Modules\Reporting\Http\Controllers\Api\V1\DashboardController;
use App\Modules\Reporting\Http\Controllers\Api\V1\DataEntryDashboardController;
use App\Modules\Reporting\Http\Controllers\Api\V1\EmployeeDocumentsReportController;
use App\Modules\Reporting\Http\Controllers\Api\V1\InventoryReportController;
use App\Modules\Reporting\Http\Controllers\Api\V1\InventoryReportDetailController;
use App\Modules\Reporting\Http\Controllers\Api\V1\OrderReportController;
use App\Modules\Reporting\Http\Controllers\Api\V1\PaymentReportController;
use App\Modules\Reporting\Http\Controllers\Api\V1\RecoveryOutstandingController;
use App\Modules\Reporting\Http\Controllers\Api\V1\RecoveryOverdueController;
use App\Modules\Reporting\Http\Controllers\Api\V1\RecoveryReportController;
use App\Modules\Reporting\Http\Controllers\Api\V1\SalesCommissionController;
use App\Modules\Reporting\Http\Controllers\Api\V1\SalesItemQuantityController;
use App\Modules\Reporting\Http\Controllers\Api\V1\SalesRecoveryController;
use App\Modules\Reporting\Http\Controllers\Api\V1\SalesReportController;
use App\Modules\Reporting\Http\Controllers\Api\V1\SalesReportDetailController;
use App\Modules\Reporting\Http\Controllers\Api\V1\StockCountReportController;
use App\Modules\Reporting\Http\Controllers\Api\V1\SupplierReportController;
use App\Modules\Reporting\Http\Controllers\Api\V1\TallySyncReportController;
use Illuminate\Support\Facades\Route;

Route::middleware('org-auth')->group(function (): void {
    Route::get('dashboard/summary', [DashboardController::class, 'summary']);
    Route::get('dashboard/branch', BranchDashboardController::class);
    Route::get('dashboard/data-entry', DataEntryDashboardController::class);
    Route::get('reports/orders', OrderReportController::class);
    Route::get('reports/inventory', InventoryReportController::class);
    Route::get('reports/inventory/details', InventoryReportDetailController::class);
    Route::get('reports/payments', PaymentReportController::class);
    Route::get('reports/suppliers', SupplierReportController::class);
    Route::get('reports/suppliers/{supplier}', [SupplierReportController::class, 'show'])->whereNumber('supplier');
    Route::get('reports/bills-payable', BillsPayableReportController::class);
    Route::get('reports/sales', SalesReportController::class);
    Route::get('reports/sales/details', SalesReportDetailController::class);
    Route::get('reports/sales/item-quantities', SalesItemQuantityController::class);
    Route::get('reports/recovery', RecoveryReportController::class);
    Route::get('reports/recovery/outstanding', RecoveryOutstandingController::class);
    Route::get('reports/recovery/overdue', RecoveryOverdueController::class);
    Route::get('reports/recovery/commission', SalesCommissionController::class);
    Route::get('reports/recovery/sales', SalesRecoveryController::class);
    Route::get('reports/recovery/sales/customers', [SalesRecoveryController::class, 'customers']);
    Route::get('reports/employee-documents', EmployeeDocumentsReportController::class);
    Route::get('reports/stock-count', StockCountReportController::class);
    Route::get('reports/tally-sync', TallySyncReportController::class);
});
