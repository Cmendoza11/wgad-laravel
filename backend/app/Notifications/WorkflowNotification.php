<?php

namespace App\Notifications;

use App\Models\Proposal;
use App\Support\Settings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Proposal workflow events: always in-app (database), and by e-mail when WGAD_MAIL_NOTIFICATIONS is on.
 */
class WorkflowNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public string $title,
        public string $message,
        public ?Proposal $proposal = null,
        public ?string $url = null,
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return config('wgad.mail_notifications') && filled($notifiable->email ?? null) ? ['database', 'mail'] : ['database'];
    }

    /**
     * The in-app notification is written right away; only e-mails wait for the queue worker,
     * so a slow mail server never delays a request.
     *
     * @return array<string, string>
     */
    public function viaConnections(): array
    {
        return ['database' => 'sync'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'title' => $this->title,
            'message' => $this->message,
            'proposal_id' => $this->proposal?->id,
            'url' => $this->url,
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject($this->title)
            ->greeting("Hello {$notifiable->name},")
            ->line($this->message);

        if ($this->url !== null) {
            $mail->action('Open the GAD Scoring System', rtrim((string) config('app.frontend_url'), '/').$this->url);
        }

        return $mail->salutation(Settings::get('office_name')."\n".Settings::get('institution_name').' – '.Settings::get('campus_name'));
    }
}
