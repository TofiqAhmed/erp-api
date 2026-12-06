<?php

namespace App\Modules\Access\Notifications;

use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class UserInvitation extends Notification
{
    public function __construct(
        public string $token,
        public string $inviterName,
        public ?string $note = null,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(User $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        $url = rtrim(config('app.frontend_url'), '/').'/accept-invite?'.http_build_query([
            'token' => $this->token,
            'email' => $notifiable->email,
        ]);

        return (new MailMessage)
            ->subject('You are invited to '.config('app.name'))
            ->view('mail.invitation', [
                'url' => $url,
                'inviterName' => $this->inviterName,
                'note' => $this->note,
            ]);
    }
}
