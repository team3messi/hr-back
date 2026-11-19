<?php

declare(strict_types=1);

namespace Modules\Workflow\Policies;

use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Workflow\Models\Delegation;

/** A manager manages their own delegations; HR (delegations.manage) manages anyone's (R18, E9). */
final class DelegationPolicy
{
    /** Everyone may list; the list only shows their own unless they hold delegations.manage. */
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function create(User $user, Employee $delegator): bool
    {
        return $user->employee_id === $delegator->id || $user->can(Permission::DelegationsManage->value);
    }

    public function revoke(User $user, Delegation $delegation): bool
    {
        return $user->employee_id === $delegation->delegator_employee_id || $user->can(Permission::DelegationsManage->value);
    }
}
