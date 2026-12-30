<?php

namespace App\Modules\Notifications\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Procurement\Services\PaymentPlanReminders;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;

/**
 * The signed-in person's own notifications, from whichever feature sent them.
 */
class NotificationController extends Controller
{
    private const SHOWN = 30;

    public function index(Request $request, PaymentPlanReminders $paymentPlans): JsonResponse
    {
        rescue(fn () => $paymentPlans->sendDueNowAndThen());

        $user = $request->user();

        return response()->json([
            'data' => $user->notifications()->limit(self::SHOWN)->get()->map(fn (DatabaseNotification $notification) => [
                'id' => $notification->id,
                'type' => $notification->type,
                'title' => $notification->data['title'] ?? '',
                'message' => $notification->data['message'] ?? null,
                'url' => $notification->data['url'] ?? null,
                'is_read' => $notification->read_at !== null,
                'created_at' => $notification->created_at?->toIso8601String(),
            ]),
            'unread_count' => $user->unreadNotifications()->count(),
        ]);
    }

    public function read(Request $request, string $notification): JsonResponse
    {
        // Looked up through the user, so nobody can touch another's.
        $request->user()->notifications()->findOrFail($notification)->markAsRead();

        return response()->json(status: 204);
    }

    public function readAll(Request $request): JsonResponse
    {
        $request->user()->unreadNotifications()->update(['read_at' => now()]);

        return response()->json(status: 204);
    }
}
