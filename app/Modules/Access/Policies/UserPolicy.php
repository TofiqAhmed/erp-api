<?php

namespace App\Modules\Access\Policies;

use App\Models\User;
use App\Modules\Access\Services\ScopeResolver;

class UserPolicy
{
    public function __construct(private readonly ScopeResolver $scopeResolver) {}

    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return $user->can('organization.manage-users');
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, User $model): bool
    {
        return $user->is($model) || ($user->can('organization.manage-users') && $this->withinScope($user, $model));
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return $user->can('organization.manage-users');
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, User $model): bool
    {
        return $user->can('organization.manage-users')
            && $this->withinScope($user, $model)
            && $user->canManageSuperAdmins($model);
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, User $model): bool
    {
        return ! $user->is($model) && $this->update($user, $model);
    }

    private function withinScope(User $user, User $model): bool
    {
        $branchIds = $this->scopeResolver->accessibleBranchIds($user);

        if ($branchIds === null) {
            return true;
        }

        return $model->branch_id !== null && in_array($model->branch_id, $branchIds, true);
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, User $model): bool
    {
        return false;
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, User $model): bool
    {
        return false;
    }
}
