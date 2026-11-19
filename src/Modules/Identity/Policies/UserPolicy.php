<?php

declare(strict_types=1);

namespace Modules\Identity\Policies;

use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;

final class UserPolicy
{
    /** S12: account list for system_admin (roles.manage) and hr (accounts.manage). */
    public function viewAny(User $actor): bool
    {
        return $actor->can(Permission::RolesManage->value) || $actor->can(Permission::AccountsManage->value);
    }

    /** S7: accounts without an employee record are created by system_admin only. */
    public function create(User $actor): bool
    {
        return $actor->can(Permission::RolesManage->value);
    }

    /** Employee accounts: HR (accounts.manage). Accounts without an employee: system_admin (roles.manage). */
    public function issueTemporaryPassword(User $actor, User $target): bool
    {
        return $target->employee_id !== null
            ? $actor->can(Permission::AccountsManage->value)
            : $actor->can(Permission::RolesManage->value);
    }

    public function assignRoles(User $actor): bool
    {
        return $actor->can(Permission::RolesManage->value);
    }
}
