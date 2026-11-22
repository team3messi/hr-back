<?php

declare(strict_types=1);

namespace Modules\Identity\Listeners;

use Illuminate\Support\Collection;
use Modules\Identity\Enums\PasswordResetRequestStatus;
use Modules\Identity\Enums\Role;
use Modules\Identity\Events\PasswordResetDecided;
use Modules\Identity\Events\PasswordResetRequested;
use Modules\Identity\Models\PasswordResetRequest;
use Modules\Identity\Models\User;
use Modules\Identity\Services\PasswordResetApproval;
use Modules\Notifications\NotificationMessage;
use Modules\Notifications\Notifier;

/**
 * H-01: submission → the active CEO and Deputy CEO (never the account itself or the requester); decision → the
 * requester, and an approval also → the OTHER seat (V9). No password and no reason text in any notice.
 */
final readonly class NotifyPasswordResetRequests
{
    public function __construct(private Notifier $notifier) {}

    public function submitted(PasswordResetRequested $event): void
    {
        $request = PasswordResetRequest::query()->with(['user', 'requestedBy'])->find($event->requestId);

        if (! $request instanceof PasswordResetRequest) {
            return;
        }

        $this->notifier->send(
            // M-1: never told to a seat holder accused in an open complaint of the employee (the request is invisible).
            $this->executives()->reject(fn (User $u): bool => $u->id === $request->user_id || $u->id === $request->requested_by_user_id
                || PasswordResetApproval::hiddenFromParty($u, $request->user)),
            $this->message('requested', $request, ['user' => $request->user->name, 'requester' => $request->requestedBy->name], toSeats: true),
        );
    }

    public function decided(PasswordResetDecided $event): void
    {
        $request = PasswordResetRequest::query()->with(['user', 'requestedBy'])->find($event->requestId);

        if (! $request instanceof PasswordResetRequest) {
            return;
        }

        $decider = $request->decided_by_user_id === null ? null : User::query()->find($request->decided_by_user_id);
        $approved = $request->status === PasswordResetRequestStatus::Approved;
        $params = ['user' => $request->user->name, 'decider' => $decider instanceof User ? $decider->name : '-'];

        $this->notifier->send([$request->requestedBy], $this->message($approved ? 'approved' : 'rejected', $request, $params));

        if ($approved) {
            $this->notifier->send(
                $this->executives()->reject(fn (User $u): bool => $u->id === $request->decided_by_user_id || $u->id === $request->user_id
                    || PasswordResetApproval::hiddenFromParty($u, $request->user)),
                $this->message('approved_other_seat', $request, $params, toSeats: true),
            );
        }
    }

    /** @return Collection<int, User> */
    private function executives(): Collection
    {
        return User::role([Role::Ceo->value, Role::DeputyCeo->value])->where('is_active', true)->get();
    }

    /**
     * M-1: notices to the SEAT HOLDERS ($toSeats) never carry the request id: a seat holder who later becomes a party
     * to a complaint of that employee must not keep a pointer to a request that is now hidden from them. They link to
     * the list, which applies the live rule. The requester's own notices keep the id.
     *
     * @param  array<string, string>  $params
     */
    private function message(string $key, PasswordResetRequest $request, array $params, bool $toSeats = false): NotificationMessage
    {
        return new NotificationMessage(
            kind: "identity.reset_request_{$key}",
            titleKey: "identity.notifications.reset_request_{$key}.title",
            bodyKey: "identity.notifications.reset_request_{$key}.body",
            params: $params,
            subjectType: $toSeats ? null : 'password_reset_request',
            subjectId: $toSeats ? null : $request->id,
            urlPath: '/password-reset-requests',
        );
    }
}
