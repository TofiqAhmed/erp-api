<?php

use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    require __DIR__.'/api/v1/auth.php';
    require __DIR__.'/api/v1/organization.php';
    require __DIR__.'/api/v1/access.php';
    require __DIR__.'/api/v1/procurement.php';
    require __DIR__.'/api/v1/import-export.php';
    require __DIR__.'/api/v1/inventory.php';
    require __DIR__.'/api/v1/reporting.php';
    require __DIR__.'/api/v1/sales.php';
    require __DIR__.'/api/v1/hr.php';
    require __DIR__.'/api/v1/notifications.php';
    require __DIR__.'/api/v1/tally-sync.php';
});
