<?php

namespace App\Modules\Procurement\Policies;

use App\Models\User;
use App\Modules\Access\Services\ScopeResolver;
use App\Modules\Procurement\Models\PurchaseOrder;

class PurchaseOrderPolicy
{
    /** Roles that may still change an order after it has left draft. */
    private const LATE_EDIT_ROLES = ['Super Admin', 'CEO', 'Branch Manager'];

    public function __construct(private readonly ScopeResolver $scopeResolver) {}

    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return $user->can('purchase-orders.view');
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, PurchaseOrder $purchaseOrder): bool
    {
        return $user->can('purchase-orders.view') && $this->withinScope($user, $purchaseOrder);
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return $user->can('purchase-orders.create');
    }

    /**
     * Determine whether the user can update the model. Drafts are edited by
     * whoever prepares orders, and orders waiting for approval by those with
     * the permission for it. The late edit roles may edit until completion.
     */
    public function update(User $user, PurchaseOrder $purchaseOrder): bool
    {
        if ($purchaseOrder->status === 'COMPLETED' || ! $this->withinScope($user, $purchaseOrder)) {
            return false;
        }

        return $user->hasAnyRole(self::LATE_EDIT_ROLES)
            || ($purchaseOrder->status === 'DRAFT'
                && ($user->can('purchase-orders.create') || $user->can('purchase-orders.manage')))
            || ($purchaseOrder->status === 'PENDING_APPROVAL' && $user->can('purchase-orders.edit-pending'));
    }

    /**
     * Determine whether the user can upload or remove documents, regardless of status.
     */
    public function manageDocuments(User $user, PurchaseOrder $purchaseOrder): bool
    {
        return ($user->can('purchase-orders.create') || $user->can('purchase-orders.manage'))
            && $this->withinScope($user, $purchaseOrder);
    }

    /**
     * Determine whether the user can record or remove payments. Only once the
     * order is approved — advances and later ETA-based instalments are all
     * paid against an approved order.
     */
    public function managePayments(User $user, PurchaseOrder $purchaseOrder): bool
    {
        return in_array($purchaseOrder->status, ['APPROVED', 'SHIPPED', 'PARTIALLY_SHIPPED', 'COMPLETED'], true)
            && ($user->can('purchase-orders.create') || $user->can('purchase-orders.manage'))
            && $this->withinScope($user, $purchaseOrder);
    }

    /**
     * Determine whether the user can plan when the order's supplier is paid.
     */
    public function planPayments(User $user, PurchaseOrder $purchaseOrder): bool
    {
        return in_array($purchaseOrder->status, PurchaseOrder::PAYABLE_STATUSES, true)
            && $user->can('purchase-orders.plan-payments')
            && $this->withinScope($user, $purchaseOrder);
    }

    /**
     * Determine whether the user can set the Tally import number,
     * regardless of status — it's recorded whenever the order is imported
     * into Tally, which can happen at any stage.
     */
    public function updateTallyImportNumber(User $user, PurchaseOrder $purchaseOrder): bool
    {
        return ($user->can('purchase-orders.create') || $user->can('purchase-orders.manage'))
            && $this->withinScope($user, $purchaseOrder);
    }

    /**
     * Determine whether the user can revise freight and additional costs.
     * Only once approved: before that the order itself is still editable or
     * under review, afterwards the real charges often arrive months later.
     */
    public function reviseCharges(User $user, PurchaseOrder $purchaseOrder): bool
    {
        return in_array($purchaseOrder->status, ['APPROVED', 'SHIPPED', 'PARTIALLY_SHIPPED', 'COMPLETED'], true)
            && ($user->can('purchase-orders.create') || $user->can('purchase-orders.manage'))
            && $this->withinScope($user, $purchaseOrder);
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, PurchaseOrder $purchaseOrder): bool
    {
        return $purchaseOrder->status === 'DRAFT'
            && $user->can('purchase-orders.manage')
            && $this->withinScope($user, $purchaseOrder);
    }

    /**
     * Determine whether the user can submit the order for approval.
     */
    public function submit(User $user, PurchaseOrder $purchaseOrder): bool
    {
        return $purchaseOrder->status === 'DRAFT'
            && $user->can('purchase-orders.create')
            && $this->withinScope($user, $purchaseOrder);
    }

    /**
     * Determine whether the user can approve or reject the order.
     */
    public function approve(User $user, PurchaseOrder $purchaseOrder): bool
    {
        return $purchaseOrder->status === 'PENDING_APPROVAL'
            && $user->can('purchase-orders.approve')
            && $this->withinScope($user, $purchaseOrder);
    }

    private function withinScope(User $user, PurchaseOrder $purchaseOrder): bool
    {
        $branchIds = $this->scopeResolver->accessibleBranchIds($user);

        return $branchIds === null || in_array($purchaseOrder->branch_id, $branchIds, true);
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, PurchaseOrder $purchaseOrder): bool
    {
        return false;
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, PurchaseOrder $purchaseOrder): bool
    {
        return false;
    }
}
