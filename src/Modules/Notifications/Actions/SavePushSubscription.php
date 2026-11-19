<?php

declare(strict_types=1);

namespace Modules\Notifications\Actions;

use Illuminate\Support\Facades\DB;
use Modules\Identity\Models\User;
use Modules\Notifications\Models\PushSubscription;

/** Registers (or re-registers) this browser for the user; an endpoint moves to whoever subscribed last. */
final class SavePushSubscription
{
    public function handle(User $user, string $endpoint, string $p256dh, string $auth, ?string $userAgent): PushSubscription
    {
        return DB::transaction(fn (): PushSubscription => PushSubscription::query()->updateOrCreate(
            ['endpoint_hash' => PushSubscription::hashOf($endpoint)],
            ['user_id' => $user->id, 'endpoint' => $endpoint, 'p256dh' => $p256dh, 'auth' => $auth, 'user_agent' => $userAgent],
        ));
    }
}
