<?php

namespace App\Modules\Access;

use App\Models\User;
use App\Modules\Access\Policies\UserPolicy;
use App\Modules\Access\Services\ActiveCompanyContext;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AccessServiceProvider extends ServiceProvider
{
    /**
     * Register services.
     */
    public function register(): void
    {
        $this->app->singleton(ActiveCompanyContext::class);
    }

    /**
     * Bootstrap services.
     */
    public function boot(): void
    {
        Gate::policy(User::class, UserPolicy::class);
    }
}
