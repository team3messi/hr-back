<?php

declare(strict_types=1);

namespace Modules\Notifications\Actions;

use Modules\Identity\Models\User;
use Modules\Notifications\Models\PushSubscription;

/** Unsubscribes this browser (only the user's own subscription; unknown endpoints are ignored). */
final class DeletePushSubscription
{
    public function handle(User $user, string $endpoint): void
    {
        PushSubscription::query()->where('user_id', $user->id)->where('endpoint_hash', PushSubscription::hashOf($endpoint))->delete();
    }
}
