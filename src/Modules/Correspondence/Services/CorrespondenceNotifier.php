<?php

declare(strict_types=1);

namespace Modules\Correspondence\Services;

use Modules\Correspondence\Models\Correspondence;
use Modules\Identity\Models\User;
use Modules\Notifications\NotificationMessage;
use Modules\Notifications\Notifier;

/**
 * Correspondence notifications (§8.6, CO6): a CONFIDENTIAL letter is announced with a generic text everywhere (no
 * subject, in-app, push and email alike); otherwise the number and the subject.
 */
final readonly class CorrespondenceNotifier
{
    public function __construct(private Notifier $notifier) {}

    /** @param  iterable<User>  $users */
    public function assigned(Correspondence $letter, iterable $users): void
    {
        $this->send($letter, $users, 'correspondence_assigned');
    }

    /** @param  iterable<User>  $users */
    public function send(Correspondence $letter, iterable $users, string $kind): void
    {
        $variant = $letter->is_confidential ? 'confidential' : 'plain';

        $this->notifier->send($users, new NotificationMessage(
            kind: $kind,
            titleKey: "correspondence.notifications.{$kind}.{$variant}.title",
            bodyKey: "correspondence.notifications.{$kind}.{$variant}.body",
            params: $letter->is_confidential ? [] : ['number' => $letter->number, 'subject' => $letter->subject],
            subjectType: 'correspondence',
            subjectId: $letter->id,
            urlPath: '/correspondence/'.$letter->id,
        ));
    }
}
