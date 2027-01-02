<?php

namespace App\Modules\ImportExport\Policies;

use App\Models\User;
use App\Modules\Access\Services\ScopeResolver;
use App\Modules\ImportExport\Models\Container;
use App\Modules\ImportExport\Models\Shipment;

class ShipmentPolicy
{
    public function __construct(private readonly ScopeResolver $scopeResolver) {}

    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return $user->can('shipments.view');
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, Shipment $shipment): bool
    {
        return $user->can('shipments.view') && $this->withinScope($user, $shipment);
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return $user->can('shipments.manage');
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, Shipment $shipment): bool
    {
        return $shipment->status === 'PENDING'
            && $user->can('shipments.manage')
            && $this->withinScope($user, $shipment);
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, Shipment $shipment): bool
    {
        return $shipment->status === 'PENDING'
            && $user->can('shipments.manage')
            && $this->withinScope($user, $shipment);
    }

    /**
     * Determine whether the user can record a container's offload, or change it
     * once recorded, which has a permission of its own and no end.
     */
    public function offload(User $user, Shipment $shipment, Container $container): bool
    {
        $allowed = $container->isOffloaded()
            ? $user->can('shipments.edit-offload')
            : $shipment->status !== 'COMPLETE' && $user->can('shipments.manage');

        return $allowed && $this->withinScope($user, $shipment);
    }

    private function withinScope(User $user, Shipment $shipment): bool
    {
        $branchIds = $this->scopeResolver->accessibleBranchIds($user);

        return $branchIds === null || in_array($shipment->branch_id, $branchIds, true);
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, Shipment $shipment): bool
    {
        return false;
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, Shipment $shipment): bool
    {
        return false;
    }
}
