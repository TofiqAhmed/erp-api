<?php

namespace App\Modules\Organization\Policies;

use App\Models\User;
use App\Modules\Access\Services\ScopeResolver;
use App\Modules\Organization\Models\Branch;

class BranchPolicy
{
    public function __construct(private readonly ScopeResolver $scopeResolver) {}

    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return true;
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, Branch $branch): bool
    {
        return true;
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return $user->can('organization.manage-branches');
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, Branch $branch): bool
    {
        return $user->can('organization.manage-branches') && $this->withinScope($user, $branch);
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, Branch $branch): bool
    {
        return $this->update($user, $branch);
    }

    private function withinScope(User $user, Branch $branch): bool
    {
        $branchIds = $this->scopeResolver->accessibleBranchIds($user);

        return $branchIds === null || in_array($branch->id, $branchIds, true);
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, Branch $branch): bool
    {
        return false;
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, Branch $branch): bool
    {
        return false;
    }
}
