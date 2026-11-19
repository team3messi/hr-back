<?php

declare(strict_types=1);

namespace Modules\Notifications\Actions;

use Modules\Identity\Models\User;

final class CountUnreadNotifications
{
    public function handle(User $user): int
    {
        return $user->unreadNotifications()->count();
    }
}
