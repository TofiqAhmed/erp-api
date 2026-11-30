<?php

namespace App\Modules\Access;

use App\Models\User;
use App\Modules\Access\Policies\UserPolicy;
use App\Modules\Access\Services\ActiveCompanyContext;
use App\Modules\Access\Services\PermissionResolver;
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

        // Replaces the permission package's own check (switched off in
        // config/permission.php) so that a user's branch is taken into
        // account. Permission names contain a dot; policy abilities don't.
        Gate::before(fn (User $user, string $ability) => str_contains($ability, '.')
            ? (app(PermissionResolver::class)->allows($user, $ability) ?: null)
            : null);
    }
}
