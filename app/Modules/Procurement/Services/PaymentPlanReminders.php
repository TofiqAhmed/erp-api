<?php

namespace App\Modules\Procurement\Services;

use App\Models\User;
use App\Modules\Access\Services\PermissionResolver;
use App\Modules\Notifications\Notifications\AppNotification;
use App\Modules\Notifications\Services\Notifier;
use App\Modules\Procurement\Models\PurchaseOrder;
use App\Modules\Procurement\Models\PurchaseOrderPaymentPlan;
use Illuminate\Support\Facades\Cache;

/**
 * Reminds the Super Admins and whoever planned a payment, the day before and
 * on the day.
 *
 * The server runs no scheduled jobs. Notifications only show in the app, and
 * every open page keeps asking for them, so that is what sets this off.
 */
class PaymentPlanReminders
{
    private const EVERY_MINUTES = 5;

    public function __construct(private readonly Notifier $notifier) {}

    public function sendDueNowAndThen(): void
    {
        if (Cache::add('payment-plan-reminders', true, now()->addMinutes(self::EVERY_MINUTES))) {
            $this->sendDue();
        }
    }

    public function sendDue(): void
    {
        $today = PurchaseOrderPaymentPlan::today();

        $plans = PurchaseOrderPaymentPlan::query()
            ->open()
            ->where(fn ($query) => $query
                ->where(fn ($q) => $q->whereDate('planned_date', $today)->whereNull('reminded_on_day_at'))
                ->orWhere(fn ($q) => $q->whereDate('planned_date', PurchaseOrderPaymentPlan::tomorrow())->whereNull('reminded_day_before_at')))
            // Whoever's page sets this off may not see the order themselves.
            ->with(['createdBy', 'purchaseOrder' => fn ($query) => $query->withoutGlobalScopes()->with(['supplier', 'currency', 'payments'])])
            ->get()
            ->filter(fn (PurchaseOrderPaymentPlan $plan): bool => in_array($plan->purchaseOrder->status, PurchaseOrder::PAYABLE_STATUSES, true)
                && $plan->status() !== 'CLOSED');

        if ($plans->isEmpty()) {
            return;
        }

        $superAdmins = User::query()
            ->whereHas('roles', fn ($query) => $query->where('name', PermissionResolver::SUPER_ADMIN))
            ->get();

        foreach ($plans as $plan) {
            $isToday = $plan->planned_date->toDateString() === $today;
            $sentAt = $isToday ? 'reminded_on_day_at' : 'reminded_day_before_at';

            // Two pages may ask at once: only the one that marks it sends it.
            if (PurchaseOrderPaymentPlan::query()->whereKey($plan->id)->whereNull($sentAt)->update([$sentAt => now()]) === 1) {
                $this->notifier->send($superAdmins->concat([$plan->createdBy]), $this->reminder($plan, $isToday), actorToo: true);
            }
        }
    }

    private function reminder(PurchaseOrderPaymentPlan $plan, bool $isToday): AppNotification
    {
        $order = $plan->purchaseOrder;

        return new AppNotification(
            $isToday ? 'payment-plan.today' : 'payment-plan.tomorrow',
            $isToday ? 'Supplier payment planned for today' : 'Supplier payment planned for tomorrow',
            implode(', ', array_filter([
                $order->supplier?->name,
                $order->po_number,
                trim($order->currency?->code.' '.number_format((float) $plan->amount, 2)),
                $plan->planned_date->format('j M Y'),
            ])).". Planned by {$plan->createdBy->name}.",
            '/payment-planning?search='.rawurlencode($order->po_number),
        );
    }
}
