<?php

namespace App\Modules\Access\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Access\Services\PermissionResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;

/**
 * The audit trail of who did what. For Super Admin only.
 */
class ActivityLogController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        abort_unless($request->user()->hasRole(PermissionResolver::SUPER_ADMIN), 403);

        $filters = $request->validate([
            'user' => ['nullable', 'string', 'max:255'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);

        $logs = Activity::query()
            ->with('causer')
            ->when($filters['user'] ?? null, fn (Builder $query, string $term) => $query
                ->where('causer_type', (new User)->getMorphClass())
                ->whereIn('causer_id', User::query()
                    ->where('name', 'like', "%{$term}%")
                    ->orWhere('email', 'like', "%{$term}%")
                    ->select('id')))
            ->when($filters['from'] ?? null, fn (Builder $query, string $date) => $query->whereDate('created_at', '>=', $date))
            ->when($filters['to'] ?? null, fn (Builder $query, string $date) => $query->whereDate('created_at', '<=', $date))
            ->latest('id')
            ->paginate(25);

        return response()->json([
            'data' => collect($logs->items())->map(fn (Activity $log) => [
                'id' => $log->id,
                'created_at' => $log->created_at,
                'user' => $log->causer?->only(['name', 'email']),
                'action' => $log->description,
                'record' => $log->subject_type ? Str::headline(class_basename($log->subject_type)).' #'.$log->subject_id : null,
                'properties' => $log->properties,
            ]),
            'current_page' => $logs->currentPage(),
            'last_page' => $logs->lastPage(),
            'total' => $logs->total(),
        ]);
    }
}
