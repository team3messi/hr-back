<?php

declare(strict_types=1);

namespace Modules\Identity\Listeners;

use Modules\Identity\Enums\Role;
use Modules\Identity\Events\AccountStatusChanged;
use Modules\Identity\Models\User;
use Modules\Notifications\NotificationMessage;
use Modules\Notifications\Notifier;

/** V9: same audience as NotifyProtectedRolesChanged: the active CEO and Deputy CEO. */
final readonly class NotifyAccountStatusChanged
{
    public function __construct(private Notifier $notifier) {}

    public function handle(AccountStatusChanged $event): void
    {
        if ($event->protectedRoles === []) {
            return; // an ordinary account: no notice (the event is for other listeners)
        }

        $user = User::query()->find($event->userId);
        $actor = $event->actorUserId !== null ? User::query()->find($event->actorUserId) : null;

        if (! $user instanceof User) {
            return;
        }

        $recipients = User::role([Role::Ceo->value, Role::DeputyCeo->value])->where('is_active', true)->get();
        $kind = $event->active ? 'account_activated' : 'account_deactivated';

        $this->notifier->send($recipients, new NotificationMessage(
            kind: "identity.{$kind}",
            titleKey: "identity.notifications.{$kind}.title",
            bodyKey: "identity.notifications.{$kind}.body",
            params: [
                'user' => $user->name,
                'actor' => $actor instanceof User ? $actor->name : 'system',
                'roles' => implode(', ', $event->protectedRoles),
            ],
            subjectType: 'user',
            subjectId: $user->id,
            urlPath: "/users/{$user->id}",
        ));
    }
}
