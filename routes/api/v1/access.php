<?php

use App\Modules\Access\Http\Controllers\Api\V1\ActivityLogController;
use App\Modules\Access\Http\Controllers\Api\V1\DataResetController;
use App\Modules\Access\Http\Controllers\Api\V1\InvitationController;
use App\Modules\Access\Http\Controllers\Api\V1\LoginEventController;
use App\Modules\Access\Http\Controllers\Api\V1\RoleController;
use App\Modules\Access\Http\Controllers\Api\V1\RolePermissionController;
use App\Modules\Access\Http\Controllers\Api\V1\UserController;
use Illuminate\Support\Facades\Route;

Route::middleware('org-auth')->group(function (): void {
    Route::post('users/invite', [UserController::class, 'invite'])->middleware('throttle:10,1');
    Route::get('activity-logs', ActivityLogController::class);
    Route::get('login-events', LoginEventController::class);
    Route::apiResource('users', UserController::class);
    Route::get('roles', [RoleController::class, 'index']);
    Route::get('roles/options', [RoleController::class, 'options']);
    Route::get('permissions', [RoleController::class, 'permissions']);
    Route::put('roles/{role}/permissions', [RolePermissionController::class, 'update']);
    Route::delete('roles/{role}/permissions', [RolePermissionController::class, 'destroy']);
});

Route::post('invitations/check', [InvitationController::class, 'check'])->middleware('throttle:30,1');
Route::post('invitations/accept', [InvitationController::class, 'accept'])->middleware('throttle:10,1');

Route::get('system/reset-data', DataResetController::class)->middleware('throttle:5,1');
