<?php

namespace App\Modules\Procurement\Policies;

use App\Models\User;
use App\Modules\Access\Services\ScopeResolver;
use App\Modules\Procurement\Models\Supplier;

class SupplierPolicy
{
    public function __construct(private readonly ScopeResolver $scopeResolver) {}

    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return $user->can('suppliers.view');
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, Supplier $supplier): bool
    {
        return $user->can('suppliers.view') && $this->withinScope($user, $supplier);
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return $user->can('suppliers.manage');
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, Supplier $supplier): bool
    {
        return $user->can('suppliers.manage') && $this->withinScope($user, $supplier);
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, Supplier $supplier): bool
    {
        return $this->update($user, $supplier);
    }

    private function withinScope(User $user, Supplier $supplier): bool
    {
        if ($supplier->company_id === null) {
            return true;
        }

        $companyIds = $this->scopeResolver->accessibleCompanyIds($user);

        return $companyIds === null || in_array($supplier->company_id, $companyIds, true);
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, Supplier $supplier): bool
    {
        return false;
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, Supplier $supplier): bool
    {
        return false;
    }
}
