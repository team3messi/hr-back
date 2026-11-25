<?php

declare(strict_types=1);

namespace Modules\Notifications\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Modules\Identity\Models\User;
use Modules\Notifications\Listeners\QueueWebPush;
use Modules\Notifications\NotificationMessage;
use Modules\Shared\Services\MailSwitch;

/**
 * The email copy of a notification, queued. Written in the recipient's language (HasLocalePreference, E7).
 * The button opens the related page in hr-front. Confidential kinds carry a generic text only (G-21).
 */
final class EmailNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /** A transient SMTP failure is retried (go-live M2). */
    public int $tries = 3;

    /** @var list<int> seconds before each retry */
    public array $backoff = [60, 300];

    /**
     * @param  bool  $evenIfInactive  G-15: only for telling the person whose account was just disabled why (sent once,
     *                                by NotifyAccountStatusChanged); every other email skips disabled accounts
     */
    public function __construct(public readonly NotificationMessage $message, public readonly bool $evenIfInactive = false)
    {
        // Never email about data that is rolled back afterwards.
        $this->afterCommit();
    }

    /** At queue time: the account may have been disabled since this was queued: then nothing is sent. */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        return $this->evenIfInactive
            || ! $notifiable instanceof User
            || User::query()->whereKey($notifiable->id)->where('is_active', true)->exists();
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        // MAIL_ENABLED off: no email channel at all (also for a copy queued before the switch was turned off).
        return MailSwitch::enabled() ? ['mail'] : [];
    }

    public function toMail(object $notifiable): MailMessage
    {
        // G-21: a confidential kind (complaints, warnings, evaluations, contract renewals) never puts names or content
        // in a mailbox: a generic subject and body, and the button to open the app.
        $confidential = QueueWebPush::isSensitive($this->message->kind);

        $mail = (new MailMessage)
            ->subject($confidential ? $this->text('push.confidential.title') : $this->message->title())
            ->line($confidential ? $this->text('push.confidential.body') : $this->message->body());

        if ($this->message->urlPath !== null) {
            $mail->action(__('notifications.open'), rtrim(config()->string('hr.frontend_url'), '/').$this->message->urlPath);
        }

        return $mail;
    }

    private function text(string $key): string
    {
        $text = __($key);

        return is_string($text) ? $text : $key;
    }
}
