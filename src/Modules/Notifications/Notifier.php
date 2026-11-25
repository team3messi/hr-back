<?php

declare(strict_types=1);

namespace Modules\Notifications;

use Illuminate\Support\Str;
use Modules\Identity\Models\User;
use Modules\Notifications\Notifications\EmailNotification;
use Modules\Notifications\Notifications\InAppNotification;
use Modules\Shared\Services\MailSwitch;

/**
 * Sends a notification to users: in-app always, plus a queued email when email is on (MAIL_ENABLED) and the user has an
 * email address. The email is queued after commit: a mail failure never touches the action that caused it.
 * Inactive accounts are skipped. Each copy is written in the recipient's own language (E7).
 */
final class Notifier
{
    /** @param  iterable<User>  $recipients */
    public function send(iterable $recipients, NotificationMessage $message): void
    {
        $sent = [];

        foreach ($recipients as $user) {
            if (! $user->is_active || isset($sent[$user->id])) {
                continue;
            }

            $sent[$user->id] = true;

            // Time-ordered id (UUID v7), so ORDER BY created_at, id is chronological within the same second.
            $inApp = new InAppNotification($message);
            $inApp->id = Str::uuid7()->toString();
            $user->notify($inApp);

            if (MailSwitch::enabled() && $user->email !== null && $user->email !== '') {
                $user->notify(new EmailNotification($message));
            }
        }
    }
}
