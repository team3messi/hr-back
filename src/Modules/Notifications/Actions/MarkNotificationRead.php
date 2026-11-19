<?php

declare(strict_types=1);

namespace Modules\Notifications\Actions;

use Illuminate\Notifications\DatabaseNotification;
use Modules\Identity\Models\User;

/** Marks one of the user's own notifications as read (404 for anyone else's). Idempotent. */
final class MarkNotificationRead
{
    public function handle(User $user, string $notificationId): DatabaseNotification
    {
        $notification = $user->notifications()->whereKey($notificationId)->firstOrFail();
        $notification->markAsRead();

        return $notification;
    }
}
