<?php

namespace App\Modules\Notifications\Notifications;

use App\Models\User;
use Illuminate\Notifications\Notification;

/**
 * The one in-app notification every feature uses. A feature supplies the words
 * and where a click leads; it does not need a class of its own.
 */
class AppNotification extends Notification
{
    /**
     * @param  string  $type  "feature.event", such as "leave.approved". The part before the dot picks the icon.
     * @param  string|null  $url  A page of the web app, such as "/hr/leaves?leave=5".
     */
    public function __construct(
        public readonly string $type,
        public readonly string $title,
        public readonly ?string $message = null,
        public readonly ?string $url = null,
    ) {}

    /**
     * Add 'mail' or another channel here to send notifications that way too.
     *
     * @return list<string>
     */
    public function via(User $notifiable): array
    {
        return ['database'];
    }

    public function databaseType(User $notifiable): string
    {
        return $this->type;
    }

    /**
     * @return array{title: string, message: string|null, url: string|null}
     */
    public function toArray(User $notifiable): array
    {
        return ['title' => $this->title, 'message' => $this->message, 'url' => $this->url];
    }
}
