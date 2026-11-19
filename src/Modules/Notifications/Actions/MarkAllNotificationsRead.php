<?php

declare(strict_types=1);

namespace Modules\Notifications\Actions;

use Modules\Identity\Models\User;

/** Marks all of the user's unread notifications as read; returns how many changed. */
final class MarkAllNotificationsRead
{
    public function handle(User $user): int
    {
        return $user->unreadNotifications()->update(['read_at' => now()]);
    }
}
