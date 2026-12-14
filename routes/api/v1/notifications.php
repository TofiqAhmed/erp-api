<?php

use App\Modules\Notifications\Http\Controllers\Api\V1\NotificationController;
use Illuminate\Support\Facades\Route;

Route::middleware('org-auth')->prefix('notifications')->group(function (): void {
    Route::get('/', [NotificationController::class, 'index']);
    Route::post('read-all', [NotificationController::class, 'readAll']);
    Route::post('{notification}/read', [NotificationController::class, 'read'])->whereUuid('notification');
});
