<?php

use App\Modules\Access\AccessServiceProvider;
use App\Modules\Organization\OrganizationServiceProvider;
use App\Providers\AppServiceProvider;

return [
    AccessServiceProvider::class,
    OrganizationServiceProvider::class,
    AppServiceProvider::class,
];
