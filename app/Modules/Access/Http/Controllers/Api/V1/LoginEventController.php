<?php

namespace App\Modules\Access\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Access\Models\LoginEvent;
use App\Modules\Access\Services\PermissionResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Who signed in, when, and from which device and place. For Super Admin only.
 */
class LoginEventController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        abort_unless($request->user()->hasRole(PermissionResolver::SUPER_ADMIN), 403);

        $filters = $request->validate([
            'user' => ['nullable', 'string', 'max:255'],
            'event' => ['nullable', Rule::in([LoginEvent::LOGIN, LoginEvent::LOGOUT, LoginEvent::FAILED, LoginEvent::BLOCKED, LoginEvent::LOCKED])],
            'ip' => ['nullable', 'string', 'max:45'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);

        $events = LoginEvent::query()
            ->with('user:id,name,email')
            ->when($filters['user'] ?? null, fn (Builder $query, string $term) => $query->where(fn (Builder $query) => $query
                ->where('email', 'like', "%{$term}%")
                ->orWhereHas('user', fn (Builder $query) => $query->where('name', 'like', "%{$term}%"))))
            ->when($filters['event'] ?? null, fn (Builder $query, string $event) => $query->where('event', $event))
            ->when($filters['ip'] ?? null, fn (Builder $query, string $ip) => $query->where('ip_address', 'like', "{$ip}%"))
            ->when($filters['from'] ?? null, fn (Builder $query, string $date) => $query->whereDate('created_at', '>=', $date))
            ->when($filters['to'] ?? null, fn (Builder $query, string $date) => $query->whereDate('created_at', '<=', $date))
            ->latest('id')
            ->paginate(25);

        return response()->json([
            'data' => collect($events->items())->map(fn (LoginEvent $event): array => [
                'id' => $event->id,
                'created_at' => $event->created_at,
                'event' => $event->event,
                'user' => $event->user?->only(['id', 'name', 'email']),
                'email' => $event->email,
                'ip_address' => $event->ip_address,
                'browser' => $event->browser,
                'platform' => $event->platform,
                'device_type' => $event->device_type,
                'user_agent' => $event->user_agent,
                'country' => $event->country,
                'city' => $event->city,
                'latitude' => $event->latitude,
                'longitude' => $event->longitude,
            ]),
            'current_page' => $events->currentPage(),
            'last_page' => $events->lastPage(),
            'total' => $events->total(),
        ]);
    }
}
