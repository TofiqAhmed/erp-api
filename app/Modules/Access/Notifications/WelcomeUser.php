<?php

namespace App\Modules\Access\Notifications;

use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class WelcomeUser extends Notification
{
    /**
     * @return array<int, string>
     */
    public function via(User $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Welcome to '.config('app.name'))
            ->view('mail.welcome', [
                'name' => $notifiable->name,
                'email' => $notifiable->email,
                'url' => rtrim(config('app.frontend_url'), '/').'/rft-portal',
            ]);
    }
}
