<?php

declare(strict_types=1);

namespace Modules\Notifications\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Modules\Identity\Models\User;
use Modules\Notifications\Models\PushSubscription;
use Modules\Notifications\Push\PushSender;

/** Pushes one in-app notification to every browser the user subscribed; drops expired subscriptions. */
final class SendWebPush implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /** Best effort: a retry after a partial flush would deliver twice. */
    public int $tries = 1;

    /** @param  array<string, mixed>  $payload */
    public function __construct(
        public string $userId,
        public array $payload,
    ) {
        $this->afterCommit();
    }

    public function handle(PushSender $sender): void
    {
        // The account may have been disabled since this job was queued: nothing goes out (Phase 9).
        if (User::query()->whereKey($this->userId)->where('is_active', true)->doesntExist()) {
            return;
        }

        $subscriptions = PushSubscription::query()->where('user_id', $this->userId)->get();

        if ($subscriptions->isEmpty() || ! $sender->isConfigured()) {
            return;
        }

        $gone = $sender->send($subscriptions, $this->payload);

        if ($gone !== []) {
            PushSubscription::query()->whereIn('endpoint_hash', array_map(PushSubscription::hashOf(...), $gone))->delete();
        }

        PushSubscription::query()->where('user_id', $this->userId)->update(['last_used_at' => now()]);
    }
}
