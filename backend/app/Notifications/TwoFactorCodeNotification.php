<?php

namespace App\Notifications;

use App\Support\TwoFactorChallenge;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The one-time sign-in code. Sent right away (not queued): the user is waiting on the sign-in page.
 */
class TwoFactorCodeNotification extends Notification
{
    public function __construct(public string $code) {}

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
            ->subject("{$this->code} is your WGAD sign-in code")
            ->markdown('mail.two-factor-code', [
                'name' => $notifiable->name,
                'code' => $this->code,
                'minutes' => TwoFactorChallenge::CODE_TTL_SECONDS / 60,
            ]);
    }
}
