<?php

declare(strict_types=1);

namespace Modules\Notifications\Listeners;

use Modules\Identity\Events\AccountStatusChanged;
use Modules\Notifications\Models\PushSubscription;

/**
 * Phase 9: a disabled account keeps no browser subscription (its lock screen must stop receiving pushes). Queued
 * mails and pushes are also skipped at send time (EmailNotification::shouldSend, SendWebPush::handle).
 */
final class RemovePushOnDeactivation
{
    public function handle(AccountStatusChanged $event): void
    {
        if (! $event->active) {
            PushSubscription::query()->where('user_id', $event->userId)->delete();
        }
    }
}
