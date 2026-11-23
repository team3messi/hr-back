<?php

declare(strict_types=1);

namespace Modules\Identity\Policies;

use Modules\Identity\Enums\Permission;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Identity\Services\AccountAuthority;
use Modules\Identity\Services\RoleGrantGuard;
use Modules\Identity\Services\UserAbilities;

final class UserPolicy
{
    /**
     * S12: account list for system_admin (roles.manage) and hr (accounts.manage). V24 (owner, 2026-11-23): also the
     * active CEO and Deputy CEO, read-only, in the executive view (see fullView).
     */
    public function viewAny(User $actor): bool
    {
        return $this->fullView($actor)
            || ($actor->is_active && $actor->hasRole([Role::Ceo->value, Role::DeputyCeo->value]));
    }

    /** The full account view (name, password-change flag, linked employee, …): the system admin and HR only. */
    public function fullView(User $actor): bool
    {
        return $actor->can(Permission::RolesManage->value) || $actor->can(Permission::AccountsManage->value);
    }

    /**
     * One account: the list's audience (V24: the CEO / Deputy CEO see every listed account, read-only, in the executive
     * view; what they may DO on it stays V6 / V7, see UserAbilities).
     */
    public function view(User $actor, User $target): bool
    {
        return $this->viewAny($actor);
    }

    /** V7: activate / deactivate (see AccountAuthority). */
    public function changeStatus(User $actor, User $target): bool
    {
        return AccountAuthority::may($actor, $target);
    }

    /** S7: accounts without an employee record are created by system_admin only. */
    /**
     * Review fix: accounts without an employee record hold only system_admin, a sensitive role granted only by the
     * CEO (V6); so only an ACTIVE CEO creates them. The system admin has no account-creation path.
     */
    public function create(User $actor): bool
    {
        return RoleGrantGuard::isActiveCeo($actor);
    }

    /** V7: temporary passwords follow exactly the account-status rule (closes the account-takeover hole). */
    public function issueTemporaryPassword(User $actor, User $target): bool
    {
        return AccountAuthority::may($actor, $target);
    }

    /** roles.manage, roles.grant_storekeeper (HR), or an active CEO (sensitive roles). RoleGrantGuard checks the roles. */
    public function assignRoles(User $actor): bool
    {
        return RoleGrantGuard::mayUseRoleEndpoint($actor);
    }
}
