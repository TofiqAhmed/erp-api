<?php

use App\Modules\TallySync\Http\Controllers\Api\V1\EmployeeTallyLedgerController;
use App\Modules\TallySync\Http\Controllers\Api\V1\TallyCompareController;
use App\Modules\TallySync\Http\Controllers\Api\V1\TallyEmployeeReviewController;
use App\Modules\TallySync\Http\Controllers\Api\V1\TallySyncAdminController;
use App\Modules\TallySync\Http\Controllers\Api\V1\TallySyncController;
use App\Modules\TallySync\Http\Controllers\Api\V1\TallySyncRequestController;
use App\Modules\TallySync\Http\Middleware\EnsureTallySyncToken;
use Illuminate\Support\Facades\Route;

// Machine-to-machine endpoints for the on-site Tally sync agent. They use a
// dedicated token (see `php artisan tally-sync:issue-token`), not a user
// login, so the company-switcher scope middleware is intentionally absent.
Route::prefix('tally-sync')->middleware(['auth:sanctum', EnsureTallySyncToken::class])->group(function (): void {
    Route::get('state', [TallySyncController::class, 'state']);
    Route::get('reconcile', [TallySyncController::class, 'reconcile']);
    Route::post('masters', [TallySyncController::class, 'masters']);
    Route::post('vouchers', [TallySyncController::class, 'vouchers']);
    Route::post('vouchers/presence', [TallySyncController::class, 'vouchersPresence']);
    Route::post('masters/presence', [TallySyncController::class, 'mastersPresence']);
    Route::post('heartbeat', [TallySyncController::class, 'heartbeat']);
    Route::get('requests/next', [TallySyncRequestController::class, 'next']);
    Route::post('requests/{syncRequest}/progress', [TallySyncRequestController::class, 'progress'])->whereNumber('syncRequest');
    Route::post('requests/{syncRequest}/listing', [TallyCompareController::class, 'listing'])->whereNumber('syncRequest');
});

// The Tally Sync page (Super Admin or tally-sync.access), on the normal user login.
Route::prefix('tally-sync-admin')->middleware('org-auth')->group(function (): void {
    Route::get('overview', [TallySyncAdminController::class, 'overview']);
    Route::get('events', [TallySyncAdminController::class, 'events']);
    Route::get('batches', [TallySyncAdminController::class, 'batches']);
    Route::get('masters', [TallySyncAdminController::class, 'masters']);
    Route::get('masters/{master}', [TallySyncAdminController::class, 'master'])->whereNumber('master');
    Route::get('vouchers', [TallySyncAdminController::class, 'vouchers']);
    Route::get('vouchers/{voucher}', [TallySyncAdminController::class, 'voucher'])->whereNumber('voucher');
    Route::get('requests', [TallySyncRequestController::class, 'index']);
    Route::post('requests', [TallySyncRequestController::class, 'store']);
    Route::post('requests/{syncRequest}/cancel', [TallySyncRequestController::class, 'cancel'])->whereNumber('syncRequest');
    Route::get('compare/{syncRequest}', [TallyCompareController::class, 'show'])->whereNumber('syncRequest');
    Route::get('compare/{syncRequest}/vouchers', [TallyCompareController::class, 'vouchers'])->whereNumber('syncRequest');
    Route::post('compare/{syncRequest}/fix', [TallyCompareController::class, 'fix'])->whereNumber('syncRequest');
});

// An employee's Tally ledgers and balances, on their HR page.
Route::prefix('hr/employees/{employee}/tally-ledgers')->middleware('org-auth')->group(function (): void {
    Route::get('/', [EmployeeTallyLedgerController::class, 'index']);
    Route::get('unlinked', [EmployeeTallyLedgerController::class, 'unlinked']);
    Route::post('/', [EmployeeTallyLedgerController::class, 'store']);
    Route::delete('{tallyGuid}', [EmployeeTallyLedgerController::class, 'destroy']);
});

// Every Tally employee ledger and who it belongs to, for HR to link in one place.
Route::prefix('hr/tally-ledgers')->middleware('org-auth')->group(function (): void {
    Route::get('/', [TallyEmployeeReviewController::class, 'index']);
    Route::put('/', [TallyEmployeeReviewController::class, 'update']);
    Route::delete('{tallyGuid}', [TallyEmployeeReviewController::class, 'destroy']);
});
