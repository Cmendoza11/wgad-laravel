<?php

namespace App\Notifications;

use App\Support\OneTimePassword;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The one-time password e-mailed when an account is approved. Sent right away (not queued) so the administrator
 * learns at once whether it could be delivered.
 */
class OneTimePasswordNotification extends Notification
{
    public function __construct(public string $password) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Your '.config('app.name').' account is ready')
            ->markdown('mail.one-time-password', [
                'name' => $notifiable->name,
                'email' => $notifiable->email,
                'password' => $this->password,
                'hours' => OneTimePassword::VALID_HOURS,
                'loginUrl' => rtrim((string) config('app.frontend_url'), '/').'/login',
            ]);
    }
}
