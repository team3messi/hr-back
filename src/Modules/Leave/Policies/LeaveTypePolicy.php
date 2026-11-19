<?php

declare(strict_types=1);

namespace Modules\Leave\Policies;

use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Leave\Models\LeaveType;

/** The type list is readable by any logged-in user (dropdowns); leave_types.manage (hr) changes it. */
final class LeaveTypePolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return $user->can(Permission::LeaveTypesManage->value);
    }

    public function update(User $user, LeaveType $type): bool
    {
        return $user->can(Permission::LeaveTypesManage->value);
    }
}
