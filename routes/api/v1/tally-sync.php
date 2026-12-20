<?php

use App\Modules\TallySync\Http\Controllers\Api\V1\TallySyncAdminController;
use App\Modules\TallySync\Http\Controllers\Api\V1\TallySyncController;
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
});

// Read-only views for the admin panel (Super Admin), on the normal user login.
Route::prefix('tally-sync-admin')->middleware('org-auth')->group(function (): void {
    Route::get('overview', [TallySyncAdminController::class, 'overview']);
    Route::get('events', [TallySyncAdminController::class, 'events']);
    Route::get('batches', [TallySyncAdminController::class, 'batches']);
});
