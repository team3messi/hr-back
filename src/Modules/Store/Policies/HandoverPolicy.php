<?php

declare(strict_types=1);

namespace Modules\Store\Policies;

use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Store\Models\Handover;

/** view: Handover::isVisibleTo; create / scan upload: store.handover; acknowledge: the receiving employee. */
final class HandoverPolicy
{
    public function view(User $user, Handover $handover): bool
    {
        return $handover->isVisibleTo($user);
    }

    public function create(User $user): bool
    {
        return $user->can(Permission::StoreHandover->value);
    }

    public function attach(User $user, Handover $handover): bool
    {
        return $user->can(Permission::StoreHandover->value);
    }

    public function acknowledge(User $user, Handover $handover): bool
    {
        return $user->employee_id !== null && $user->employee_id === $handover->received_by_employee_id;
    }
}
