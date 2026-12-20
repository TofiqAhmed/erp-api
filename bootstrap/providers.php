<?php

use App\Modules\Access\AccessServiceProvider;
use App\Modules\ImportExport\ImportExportServiceProvider;
use App\Modules\Inventory\InventoryServiceProvider;
use App\Modules\Organization\OrganizationServiceProvider;
use App\Modules\Procurement\ProcurementServiceProvider;
use App\Modules\TallySync\TallySyncServiceProvider;
use App\Providers\AppServiceProvider;

return [
    AccessServiceProvider::class,
    ImportExportServiceProvider::class,
    InventoryServiceProvider::class,
    OrganizationServiceProvider::class,
    ProcurementServiceProvider::class,
    TallySyncServiceProvider::class,
    AppServiceProvider::class,
];
