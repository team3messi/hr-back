<?php

declare(strict_types=1);

namespace Modules\Identity\Services;

use Modules\Identity\Enums\Permission;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;

/**
 * V7: who may act on an ACCOUNT (disable / enable, temporary password). Never one's own.
 *  - the CEO's account → only an active Deputy CEO;
 *  - the Deputy CEO's account → only an active CEO;
 *  - hr and system_admin accounts → an active CEO, Deputy CEO or system admin (V48);
 *  - any other account → HR (accounts.manage) for employee accounts, the system admin (roles.manage) for accounts
 *    without an employee record.
 */
final class AccountAuthority
{
    public static function may(User $actor, User $target): bool
    {
        if ($actor->is($target) || ! $actor->is_active) {
            return false;
        }

        $sensitive = self::sensitiveRequirement($target);

        if ($sensitive !== null) {
            return $actor->hasRole(array_map(fn (Role $role): string => $role->value, $sensitive));
        }

        return $target->employee_id !== null
            ? $actor->can(Permission::AccountsManage->value)
            : $actor->can(Permission::RolesManage->value);
    }

    /**
     * The roles one of which the actor must hold for a SENSITIVE account, or null for an ordinary account.
     *
     * @return list<Role>|null
     */
    public static function sensitiveRequirement(User $target): ?array
    {
        return match (true) {
            $target->hasRole(Role::Ceo->value) => [Role::DeputyCeo],
            $target->hasRole(Role::DeputyCeo->value) => [Role::Ceo],
            $target->hasRole([Role::Hr->value, Role::SystemAdmin->value]) => [Role::Ceo, Role::DeputyCeo, Role::SystemAdmin],
            default => null,
        };
    }
}
