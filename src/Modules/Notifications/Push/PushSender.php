<?php

declare(strict_types=1);

namespace Modules\Notifications\Push;

use Modules\Notifications\Models\PushSubscription;

/** Delivers one payload to browser subscriptions (Web Push). Swappable in tests. */
interface PushSender
{
    public function isConfigured(): bool;

    /**
     * @param  iterable<PushSubscription>  $subscriptions
     * @param  array<string, mixed>  $payload
     * @return list<string> endpoints that are gone (expired / unsubscribed) and must be deleted
     */
    public function send(iterable $subscriptions, array $payload): array;
}
