<?php

declare(strict_types=1);

namespace Modules\Identity\Listeners;

use Modules\Identity\Enums\Role;
use Modules\Identity\Events\ProtectedRolesChanged;
use Modules\Identity\Models\User;
use Modules\Notifications\NotificationMessage;
use Modules\Notifications\Notifier;

/** V9: every grant or removal of ceo, deputy_ceo, hr or system_admin is announced to the CEO and the Deputy CEO. */
final readonly class NotifyProtectedRolesChanged
{
    public function __construct(private Notifier $notifier) {}

    public function handle(ProtectedRolesChanged $event): void
    {
        $user = User::query()->find($event->userId);
        $actor = $event->actorUserId !== null ? User::query()->find($event->actorUserId) : null;

        if (! $user instanceof User) {
            return;
        }

        $recipients = User::role([Role::Ceo->value, Role::DeputyCeo->value])->where('is_active', true)->get();

        $this->notifier->send($recipients, new NotificationMessage(
            kind: 'identity.protected_roles_changed',
            titleKey: 'identity.notifications.protected_roles_changed.title',
            bodyKey: 'identity.notifications.protected_roles_changed.body',
            params: [
                'user' => $user->name,
                'actor' => $actor instanceof User ? $actor->name : 'system',
                'added' => $event->added === [] ? '-' : implode(', ', $event->added),
                'removed' => $event->removed === [] ? '-' : implode(', ', $event->removed),
            ],
            subjectType: 'user',
            subjectId: $user->id,
            urlPath: "/users/{$user->id}",
        ));
    }
}
