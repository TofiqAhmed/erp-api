<?php

use App\Modules\Access\Http\Controllers\Api\V1\RoleController;
use App\Modules\Access\Http\Controllers\Api\V1\RolePermissionController;
use App\Modules\Access\Http\Controllers\Api\V1\UserController;
use Illuminate\Support\Facades\Route;

Route::middleware('org-auth')->group(function (): void {
    Route::apiResource('users', UserController::class);
    Route::get('roles', [RoleController::class, 'index']);
    Route::get('permissions', [RoleController::class, 'permissions']);
    Route::put('roles/{role}/permissions', [RolePermissionController::class, 'update']);
    Route::delete('roles/{role}/permissions', [RolePermissionController::class, 'destroy']);
});
