<?php

declare(strict_types=1);

namespace Modules\Notifications\Notifications;

use Illuminate\Notifications\Notification;
use Modules\Notifications\NotificationMessage;

/**
 * In-app notification (database channel), stored immediately. Laravel sends it in the recipient's
 * language (User implements HasLocalePreference, E7), so the stored title/body are in that language.
 */
final class InAppNotification extends Notification
{
    public function __construct(public readonly NotificationMessage $message) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return $this->message->toArray();
    }

    public function databaseType(object $notifiable): string
    {
        return $this->message->kind;
    }
}
