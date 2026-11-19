<?php

declare(strict_types=1);

namespace Modules\Notifications\Push;

use Illuminate\Support\Facades\Log;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;

/** Web Push with VAPID (config hr.push.*, from env VAPID_PUBLIC_KEY / VAPID_PRIVATE_KEY / VAPID_SUBJECT). */
final class WebPushSender implements PushSender
{
    public function isConfigured(): bool
    {
        return $this->key('vapid_public_key') !== '' && $this->key('vapid_private_key') !== '' && $this->key('vapid_subject') !== '';
    }

    public function send(iterable $subscriptions, array $payload): array
    {
        $webPush = new WebPush(['VAPID' => [
            'subject' => $this->key('vapid_subject'),
            'publicKey' => $this->key('vapid_public_key'),
            'privateKey' => $this->key('vapid_private_key'),
        ]]);
        $body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        foreach ($subscriptions as $subscription) {
            $webPush->queueNotification(new Subscription($subscription->endpoint, $subscription->p256dh, $subscription->auth, 'aes128gcm'), $body);
        }

        $gone = [];

        foreach ($webPush->flush() as $report) {
            if ($report->isSubscriptionExpired()) {
                $gone[] = $report->getEndpoint();
            } elseif (! $report->isSuccess()) {
                Log::warning('Web Push delivery failed', ['reason' => $report->getReason()]);
            }
        }

        return $gone;
    }

    private function key(string $name): string
    {
        $value = config('hr.push.'.$name);

        return is_string($value) ? $value : '';
    }
}
