<?php

declare(strict_types=1);

namespace Modules\Identity\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** G-41 (1): sent to the OLD address: someone asked to move this account's login email. Never contains the new address's link. */
final class EmailChangeRequestedNotice extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $newEmail, public readonly string $language)
    {
        // Queued only once the change is committed: a rolled-back change never mails, a mail failure never touches it.
        $this->afterCommit();
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('identity.mail.email_change_requested.subject', [], $this->language))
            ->line(__('identity.mail.email_change_requested.body', ['email' => $this->newEmail], $this->language))
            ->line(__('identity.mail.email_change_requested.warning', [], $this->language));
    }
}
