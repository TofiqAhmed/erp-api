<?php

use App\Modules\Access\Http\Controllers\Api\V1\AuthController;
use App\Modules\Access\Http\Controllers\Api\V1\PasswordResetController;
use Illuminate\Support\Facades\Route;

Route::post('login', [AuthController::class, 'login'])->middleware('throttle:60,1');
Route::post('password/forgot', [PasswordResetController::class, 'send'])->middleware('throttle:5,1');
Route::post('password/check', [PasswordResetController::class, 'check'])->middleware('throttle:30,1');
Route::post('password/reset', [PasswordResetController::class, 'reset'])->middleware('throttle:10,1');

Route::middleware('auth:sanctum')->group(function (): void {
    Route::post('logout', [AuthController::class, 'logout']);
    Route::get('me', [AuthController::class, 'me']);
    Route::put('profile', [AuthController::class, 'updateProfile']);
});
