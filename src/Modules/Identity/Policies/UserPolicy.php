<?php

declare(strict_types=1);

namespace Modules\Identity\Policies;

use Modules\Identity\Enums\Permission;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Identity\Services\RoleGrantGuard;

final class UserPolicy
{
    /** S12: account list for system_admin (roles.manage) and hr (accounts.manage). */
    public function viewAny(User $actor): bool
    {
        return $actor->can(Permission::RolesManage->value) || $actor->can(Permission::AccountsManage->value);
    }

    /** One account: same audience as the list. */
    public function view(User $actor, User $target): bool
    {
        return $this->viewAny($actor);
    }

    /**
     * Activate / deactivate: never one's own account; accounts holding ceo or owner only by an active owner;
     * otherwise employee accounts by accounts.manage (HR), accounts without an employee by roles.manage.
     */
    public function changeStatus(User $actor, User $target): bool
    {
        if ($actor->is($target)) {
            return false;
        }

        if ($target->hasRole([Role::Ceo->value, Role::Owner->value])) {
            return $actor->is_active && $actor->hasRole(Role::Owner->value);
        }

        return $target->employee_id !== null
            ? $actor->can(Permission::AccountsManage->value)
            : $actor->can(Permission::RolesManage->value);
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

    /** roles.manage, or a narrow right (Administration: storekeeper only; owner: ceo/owner only). RoleGrantGuard checks the roles. */
    public function assignRoles(User $actor): bool
    {
        return RoleGrantGuard::mayUseRoleEndpoint($actor);
    }
}
