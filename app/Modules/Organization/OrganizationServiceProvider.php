<?php

namespace App\Modules\Organization;

use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Currency;
use App\Modules\Organization\Policies\BranchPolicy;
use App\Modules\Organization\Policies\CurrencyPolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class OrganizationServiceProvider extends ServiceProvider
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
        Gate::policy(Branch::class, BranchPolicy::class);
        Gate::policy(Currency::class, CurrencyPolicy::class);
    }
}
