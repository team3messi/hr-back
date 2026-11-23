<?php

declare(strict_types=1);

namespace Modules\Notifications\Listeners;

use Illuminate\Notifications\Events\NotificationSent;
use Modules\Identity\Models\User;
use Modules\Notifications\Jobs\SendWebPush;
use Modules\Notifications\Notifications\InAppNotification;
use Modules\Notifications\Push\PushSender;

/**
 * Web Push follows every in-app notification (M10): when the database channel stored an InAppNotification, a queued
 * job pushes its title / body / link to the user's browsers. Nothing happens while VAPID keys are not configured.
 * Pushes show on lock screens: confidential kinds (complaints, warnings, evaluations, contract renewals: G-21; candidates: R9) carry a generic text only.
 */
final readonly class QueueWebPush
{
    /** Kind prefixes whose text never leaves the app. */
    public const array SENSITIVE_PREFIXES = ['complaint_', 'warning_', 'performance.evaluation_', 'contract_renewal.', 'recruitment_'];

    public function __construct(private PushSender $sender) {}

    public function handle(NotificationSent $event): void
    {
        if ($event->channel !== 'database' || ! $event->notification instanceof InAppNotification || ! $event->notifiable instanceof User) {
            return;
        }

        if (! $this->sender->isConfigured()) {
            return;
        }

        $message = $event->notification->message;
        $sensitive = self::isSensitive($message->kind);

        SendWebPush::dispatch($event->notifiable->id, [
            'id' => $event->notification->id,
            'kind' => $sensitive ? 'confidential' : $message->kind,
            'title' => $sensitive ? $this->text('push.confidential.title') : $message->title(),
            'body' => $sensitive ? $this->text('push.confidential.body') : $message->body(),
            'url_path' => $message->urlPath,
        ]);
    }

    public static function isSensitive(string $kind): bool
    {
        foreach (self::SENSITIVE_PREFIXES as $prefix) {
            if (str_starts_with($kind, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private function text(string $key): string
    {
        $text = __($key);

        return is_string($text) ? $text : $key;
    }
}
