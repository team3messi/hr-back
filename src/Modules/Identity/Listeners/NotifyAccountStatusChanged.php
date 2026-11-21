<?php

declare(strict_types=1);

namespace Modules\Identity\Listeners;

use Modules\Identity\Enums\Role;
use Modules\Identity\Events\AccountStatusChanged;
use Modules\Identity\Models\User;
use Modules\Notifications\NotificationMessage;
use Modules\Notifications\Notifier;

/** Same audience as NotifyProtectedRolesChanged: the active owners and CEOs. */
final readonly class NotifyAccountStatusChanged
{
    public function __construct(private Notifier $notifier) {}

    public function handle(AccountStatusChanged $event): void
    {
        $user = User::query()->find($event->userId);
        $actor = $event->actorUserId !== null ? User::query()->find($event->actorUserId) : null;

        if (! $user instanceof User) {
            return;
        }

        $recipients = User::role([Role::Owner->value, Role::Ceo->value])->where('is_active', true)->get();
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
