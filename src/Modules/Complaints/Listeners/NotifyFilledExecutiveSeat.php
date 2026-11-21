<?php

declare(strict_types=1);

namespace Modules\Complaints\Listeners;

use Modules\Complaints\Enums\ComplaintChannel;
use Modules\Complaints\Notifications\ComplaintNotifier;
use Modules\Identity\Enums\Role;
use Modules\Identity\Events\ProtectedRolesChanged;
use Modules\Identity\Models\User;

/**
 * V20 / owner decision #1: when the CEO or the Deputy CEO seat is filled, or someone gets the hr role, the new holder
 * is told about the complaints that waited for them (one content-free notice per complaint, idempotent; never for complaints where they are a party).
 */
final readonly class NotifyFilledExecutiveSeat
{
    public function __construct(private ComplaintNotifier $notifier) {}

    public function handle(ProtectedRolesChanged $event): void
    {
        $channels = [];

        if (in_array(Role::Ceo->value, $event->added, true)) {
            $channels[] = ComplaintChannel::Ceo;
        }

        if (in_array(Role::DeputyCeo->value, $event->added, true)) {
            $channels[] = ComplaintChannel::DeputyCeo;
        }

        // Owner decision #1: a new HR member picks up the complaints that waited in the hr channel.
        if (in_array(Role::Hr->value, $event->added, true)) {
            $channels[] = ComplaintChannel::Hr;
        }

        $holder = $channels === [] ? null : User::query()->find($event->userId);

        if ($holder instanceof User) {
            $this->notifier->notifyNewSeatHolder($holder, $channels);
        }
    }
}
