<?php

declare(strict_types=1);

namespace Modules\Notifications\Listeners;

use Modules\Identity\Models\User;
use Modules\Notifications\NotificationMessage;
use Modules\Notifications\Notifier;
use Modules\Workflow\Events\DelegationCreated;
use Modules\Workflow\Events\DelegationRevoked;
use Modules\Workflow\Models\Delegation;

/**
 * #18: delegations of approval steps (R18), in-app + email in each recipient's language.
 *  - created / revoked (also by the system at the delegator's termination) → the delegate; and the delegator when
 *    someone else (e.g. delegations.manage) did it. Never the person who acted.
 */
final readonly class SendDelegationNotifications
{
    public function __construct(private Notifier $notifier) {}

    public function created(DelegationCreated $event): void
    {
        $this->send($event->delegationId, $event->actorUserId, 'created');
    }

    public function revoked(DelegationRevoked $event): void
    {
        $this->send($event->delegationId, $event->actorUserId, 'revoked');
    }

    private function send(string $delegationId, ?string $actorUserId, string $what): void
    {
        $delegation = Delegation::query()->with(['delegator.user', 'delegate.user'])->find($delegationId);

        if (! $delegation instanceof Delegation) {
            return;
        }

        $names = [
            'delegator' => ['ar' => $delegation->delegator->full_name_ar, 'en' => $delegation->delegator->full_name_en],
            'delegate' => ['ar' => $delegation->delegate->full_name_ar, 'en' => $delegation->delegate->full_name_en],
        ];
        $params = ['from' => $delegation->starts_on->toDateString(), 'to' => $delegation->ends_on->toDateString()];

        $delegate = $delegation->delegate->user;

        if ($delegate instanceof User && $delegate->id !== $actorUserId) {
            $this->notifier->send([$delegate], $this->message("delegation.{$what}_to_you", $delegation->id, $params, $names));
        }

        $delegator = $delegation->delegator->user;

        if ($delegator instanceof User && $delegator->id !== $actorUserId && $delegator->id !== $delegate?->id) {
            $this->notifier->send([$delegator], $this->message("delegation.{$what}_for_you", $delegation->id, $params, $names));
        }
    }

    /**
     * @param  array<string, string>  $params
     * @param  array<string, array{ar: string, en: string|null}>  $names
     */
    private function message(string $kind, string $id, array $params, array $names): NotificationMessage
    {
        return new NotificationMessage(
            kind: $kind,
            titleKey: "notifications.{$kind}.title",
            bodyKey: "notifications.{$kind}.body",
            params: $params,
            localizedParams: $names,
            subjectType: 'delegation',
            subjectId: $id,
            urlPath: '/delegations/'.$id,
        );
    }
}
