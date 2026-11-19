<?php

use App\Modules\Access\AccessServiceProvider;
use App\Modules\ImportExport\ImportExportServiceProvider;
use App\Modules\Organization\OrganizationServiceProvider;
use App\Modules\Procurement\ProcurementServiceProvider;
use App\Providers\AppServiceProvider;

return [
    AccessServiceProvider::class,
    ImportExportServiceProvider::class,
    OrganizationServiceProvider::class,
    ProcurementServiceProvider::class,
    AppServiceProvider::class,
];
