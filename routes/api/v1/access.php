<?php

use App\Modules\Access\Http\Controllers\Api\V1\RoleController;
use App\Modules\Access\Http\Controllers\Api\V1\UserController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:sanctum')->group(function (): void {
    Route::apiResource('users', UserController::class);
    Route::get('roles', [RoleController::class, 'index']);
    Route::get('permissions', [RoleController::class, 'permissions']);
});
