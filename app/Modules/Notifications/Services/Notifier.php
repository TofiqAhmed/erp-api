<?php

namespace App\Modules\Notifications\Services;

use App\Models\User;
use App\Modules\Access\Services\PermissionResolver;
use App\Modules\Access\Services\ScopeResolver;
use App\Modules\Notifications\Notifications\AppNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;

/**
 * How a feature tells people something happened:
 *
 *     $notifier->send(
 *         $notifier->usersAllowedTo('purchase-orders.approve', $order->branch_id),
 *         new AppNotification('purchase-order.submitted', 'Order waiting for approval', $order->number, "/purchase-orders/{$order->id}"),
 *     );
 */
class Notifier
{
    public function __construct(
        private readonly PermissionResolver $permissions,
        private readonly ScopeResolver $scopes,
    ) {}

    /**
     * Nobody is told about their own action, and deactivated users are left
     * out. A failure is reported but never undoes what was just done.
     * `actorToo` is for reminders, which are nobody's own action.
     *
     * @param  User|iterable<User>|null  $recipients
     */
    public function send(User|iterable|null $recipients, AppNotification $notification, bool $actorToo = false): void
    {
        rescue(function () use ($recipients, $notification, $actorToo): void {
            $users = collect($recipients instanceof User ? [$recipients] : $recipients)
                ->filter(fn (?User $user) => $user !== null && $user->is_active && ($actorToo || $user->id !== Auth::id()))
                ->unique('id');

            Notification::send($users, $notification);
        });
    }

    /**
     * Users holding a permission, and, when a branch is given, able to see it.
     *
     * @return Collection<int, User>
     */
    public function usersAllowedTo(string $permission, ?int $branchId = null): Collection
    {
        return User::query()->where('is_active', true)->with(['roles.permissions', 'permissions'])->get()
            ->filter(function (User $user) use ($permission, $branchId): bool {
                if (! $this->permissions->allows($user, $permission)) {
                    return false;
                }

                $branches = $branchId === null ? null : $this->scopes->trueAccessibleBranchIds($user);

                return $branches === null || in_array($branchId, $branches, false);
            })
            ->values();
    }
}
