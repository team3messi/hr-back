<?php

declare(strict_types=1);

namespace Modules\Identity\Listeners;

use Modules\Identity\Enums\Role;
use Modules\Identity\Events\AccountStatusChanged;
use Modules\Identity\Models\User;
use Modules\Notifications\NotificationMessage;
use Modules\Notifications\Notifications\EmailNotification;
use Modules\Notifications\Notifier;
use Modules\Shared\Services\MailSwitch;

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

        $message = new NotificationMessage(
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
        );

        $this->notifier->send($recipients, $message);

        // G-15: the person whose account changed is told too, by email, even when the account is now disabled (the
        // Notifier skips inactive users) and even when they are the seat holder the recipients above no longer list.
        if (MailSwitch::enabled() && $user->email !== null && $user->email !== '' && ! ($user->is_active && $recipients->contains(fn (User $r): bool => $r->is($user)))) {
            $user->notify(new EmailNotification($message, evenIfInactive: true));
        }
    }
}
