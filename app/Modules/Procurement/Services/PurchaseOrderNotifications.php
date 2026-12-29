<?php

namespace App\Modules\Procurement\Services;

use App\Models\User;
use App\Modules\Access\Services\PermissionResolver;
use App\Modules\Notifications\Notifications\AppNotification;
use App\Modules\Notifications\Services\Notifier;
use App\Modules\Procurement\Models\PurchaseOrder;
use Illuminate\Notifications\DatabaseNotification;

/**
 * Who hears about a purchase order's approval: everyone who may approve it
 * when it is sent or changed, and whoever sent it and the Super Admins once it
 * is decided.
 */
class PurchaseOrderNotifications
{
    private const SUBMITTED = 'purchase-order.submitted';

    private const CHANGED = 'purchase-order.changed';

    public function __construct(private readonly Notifier $notifier) {}

    public function submitted(PurchaseOrder $order): void
    {
        $requester = $order->latestApprovalRequest()?->requestedBy;

        $this->tellApprovers($order, self::SUBMITTED, ($requester->name ?? 'Someone').' sent a purchase order for approval');
    }

    /**
     * Edited while it waits: approvers must not decide on what they read before.
     */
    public function changed(PurchaseOrder $order, User $by): void
    {
        $this->settleRequests($order);
        $this->tellApprovers($order, self::CHANGED, "{$by->name} changed a purchase order waiting for approval");
    }

    public function approved(PurchaseOrder $order, User $by, ?string $comment): void
    {
        $this->decided($order, 'approved', $by, $comment);
    }

    public function rejected(PurchaseOrder $order, User $by, ?string $comment): void
    {
        $this->decided($order, 'rejected', $by, $comment);
    }

    private function tellApprovers(PurchaseOrder $order, string $type, string $title): void
    {
        $this->notifier->send(
            $this->notifier->usersAllowedTo('purchase-orders.approve', $order->branch_id),
            new AppNotification($type, $title, $this->summary($order), $this->url($order)),
        );
    }

    private function decided(PurchaseOrder $order, string $decision, User $by, ?string $comment): void
    {
        $this->settleRequests($order);

        $requester = $order->latestApprovalRequest()?->requestedBy;
        $type = "purchase-order.{$decision}";

        $this->notifier->send($requester, new AppNotification(
            $type,
            "Your purchase order was {$decision}",
            trim($this->summary($order).'. '.ucfirst($decision)." by {$by->name}. ".$comment),
            $this->url($order),
        ));

        // Super Admins follow every decision, whoever takes it.
        $superAdmins = User::query()
            ->whereHas('roles', fn ($query) => $query->where('name', PermissionResolver::SUPER_ADMIN))
            ->whereKeyNot($requester->id ?? 0)
            ->get();

        $this->notifier->send($superAdmins, new AppNotification(
            $type,
            "{$by->name} {$decision} a purchase order",
            trim($this->summary($order).'. Sent by '.($requester->name ?? 'someone').'. '.$comment),
            $this->url($order),
        ));
    }

    /**
     * What approvers were told before is out of date, so it stops showing as unread.
     */
    private function settleRequests(PurchaseOrder $order): void
    {
        rescue(fn () => DatabaseNotification::query()
            ->whereIn('type', [self::SUBMITTED, self::CHANGED])
            ->where('data->url', $this->url($order))
            ->whereNull('read_at')
            ->update(['read_at' => now()]));
    }

    private function summary(PurchaseOrder $order): string
    {
        return implode(', ', array_filter([
            $order->po_number,
            $order->supplier?->name,
            'SAR '.number_format((float) $order->total_sar_amount, 2),
        ]));
    }

    private function url(PurchaseOrder $order): string
    {
        return "/purchase-orders/{$order->id}";
    }
}
