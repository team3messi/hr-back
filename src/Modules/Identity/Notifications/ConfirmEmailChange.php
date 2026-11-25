<?php

declare(strict_types=1);

namespace Modules\Identity\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** G-41 (2): sent to the NEW address: the change takes effect only when this link is used (24 h). */
final class ConfirmEmailChange extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $token, public readonly string $language)
    {
        // Queued only once the change is committed: a rolled-back change never mails, a mail failure never touches it.
        $this->afterCommit();
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function url(): string
    {
        return config()->string('hr.frontend_url').config()->string('hr.confirm_email_path').'?'.http_build_query(['token' => $this->token]);
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('identity.mail.confirm_email_change.subject', [], $this->language))
            ->line(__('identity.mail.confirm_email_change.body', [], $this->language))
            ->action(__('identity.mail.confirm_email_change.action', [], $this->language), $this->url());
    }
}
