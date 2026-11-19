<?php

declare(strict_types=1);

namespace Modules\Notifications\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Notifications\DatabaseNotification;
use Modules\Identity\Models\User;

/** The user's own in-app notifications, newest first. */
final class ListNotifications
{
    /** @return LengthAwarePaginator<int, DatabaseNotification> */
    public function handle(User $user, bool $unreadOnly, int $perPage): LengthAwarePaginator
    {
        return $user->notifications()
            ->when($unreadOnly, fn ($query) => $query->whereNull('read_at'))
            ->reorder()
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage);
    }
}
