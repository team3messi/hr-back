<?php

declare(strict_types=1);

namespace Modules\Identity\Listeners;

use Illuminate\Support\Collection;
use Modules\Identity\Enums\Role;
use Modules\Identity\Events\SensitiveAccountChanged;
use Modules\Identity\Events\SensitivePasswordIssued;
use Modules\Identity\Events\SensitivePermissionsChanged;
use Modules\Identity\Events\TemporaryPasswordIssued;
use Modules\Identity\Models\User;
use Modules\Notifications\NotificationMessage;
use Modules\Notifications\Notifier;

/**
 * V9: sensitive permission changes, temporary passwords, e-mail changes and password resets on sensitive accounts →
 * the active CEO and Deputy CEO.
 */
final readonly class NotifySensitiveIdentityChanges
{
    public function __construct(private Notifier $notifier) {}

    public function permissions(SensitivePermissionsChanged $event): void
    {
        $this->notifier->send($this->recipients(), new NotificationMessage(
            kind: 'identity.sensitive_permissions_changed',
            titleKey: 'identity.notifications.sensitive_permissions_changed.title',
            bodyKey: 'identity.notifications.sensitive_permissions_changed.body',
            params: [
                'role' => $event->roleName,
                'actor' => $this->name($event->actorUserId),
                'added' => $event->added === [] ? '-' : implode(', ', $event->added),
                'removed' => $event->removed === [] ? '-' : implode(', ', $event->removed),
            ],
            subjectType: 'role',
            urlPath: '/roles',
        ));
    }

    public function password(SensitivePasswordIssued $event): void
    {
        $user = User::query()->find($event->userId);

        if (! $user instanceof User) {
            return;
        }

        $this->notifier->send($this->recipients()->reject(fn (User $r): bool => $r->is($user)), new NotificationMessage(
            kind: 'identity.sensitive_password_issued',
            titleKey: 'identity.notifications.sensitive_password_issued.title',
            bodyKey: 'identity.notifications.sensitive_password_issued.body',
            params: ['user' => $user->name, 'actor' => $this->name($event->actorUserId), 'roles' => implode(', ', $event->roles)],
            subjectType: 'user',
            subjectId: $user->id,
            urlPath: "/users/{$user->id}",
        ));
    }

    public function account(SensitiveAccountChanged $event): void
    {
        $user = User::query()->find($event->userId);

        if (! $user instanceof User) {
            return;
        }

        $key = $event->change === SensitiveAccountChanged::EMAIL_CHANGED ? 'sensitive_email_changed' : 'sensitive_password_reset';

        $this->notifier->send($this->recipients(), new NotificationMessage(
            kind: "identity.{$key}",
            titleKey: "identity.notifications.{$key}.title",
            bodyKey: "identity.notifications.{$key}.body",
            params: ['user' => $user->name, 'actor' => $this->name($event->actorUserId), 'roles' => implode(', ', $event->roles)],
            subjectType: 'user',
            subjectId: $user->id,
            urlPath: "/users/{$user->id}",
        ));
    }

    /** H-01: the holder of a never-used account hears that a temporary password was issued for it (no password). */
    public function temporaryPassword(TemporaryPasswordIssued $event): void
    {
        $user = User::query()->find($event->userId);

        if (! $user instanceof User) {
            return;
        }

        $this->notifier->send([$user], new NotificationMessage(
            kind: 'identity.temporary_password_issued',
            titleKey: 'identity.notifications.temporary_password_issued.title',
            bodyKey: 'identity.notifications.temporary_password_issued.body',
            params: ['actor' => $this->name($event->actorUserId)],
            subjectType: 'user',
            subjectId: $user->id,
            urlPath: '/profile',
        ));
    }

    /** @return Collection<int, User> */
    private function recipients(): Collection
    {
        return User::role([Role::Ceo->value, Role::DeputyCeo->value])->where('is_active', true)->get();
    }

    private function name(?string $userId): string
    {
        $user = $userId === null ? null : User::query()->find($userId);

        return $user instanceof User ? $user->name : 'system';
    }
}
