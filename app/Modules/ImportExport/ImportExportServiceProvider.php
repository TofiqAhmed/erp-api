<?php

namespace App\Modules\ImportExport;

use App\Modules\ImportExport\Models\Shipment;
use App\Modules\ImportExport\Policies\ShipmentPolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class ImportExportServiceProvider extends ServiceProvider
{
    /**
     * Register services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap services.
     */
    public function boot(): void
    {
        Gate::policy(Shipment::class, ShipmentPolicy::class);
    }
}
