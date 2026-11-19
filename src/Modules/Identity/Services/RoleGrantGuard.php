<?php

declare(strict_types=1);

namespace Modules\Identity\Services;

use Illuminate\Validation\ValidationException;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;

/**
 * Who may change which roles (Phase 5 Q1 lock-down + Phase 4 K11):
 *
 * - ceo / owner: only an OWNER may grant or remove them (in the app; the very first owner is created on the
 *   server with `php artisan identity:grant-role`).
 * - Nobody may give THEMSELVES a protected role (hr, administration, ceo, deputy_ceo, owner), so a system admin
 *   can never reach complaint content by promoting itself.
 * - A user without roles.manage may only change the roles their narrow right covers: roles.grant_storekeeper →
 *   storekeeper only; owner → ceo / owner only.
 */
final class RoleGrantGuard
{
    /** Roles whose grant or removal is protected and announced to the owners and the CEO. */
    public const array PROTECTED = [Role::Hr, Role::Administration, Role::Ceo, Role::DeputyCeo, Role::Owner];

    private const array OWNER_ONLY = [Role::Ceo, Role::Owner];

    public static function mayUseRoleEndpoint(User $actor): bool
    {
        return $actor->can(Permission::RolesManage->value)
            || $actor->can(Permission::RolesGrantStorekeeper->value)
            || $actor->hasRole(Role::Owner->value);
    }

    /**
     * @param  list<string>  $old
     * @param  list<string>  $new
     *
     * @throws ValidationException
     */
    public function check(User $actor, ?User $target, array $old, array $new): void
    {
        $changed = array_values(array_unique([...array_diff($new, $old), ...array_diff($old, $new)]));
        $added = array_values(array_diff($new, $old));

        if ($changed === []) {
            return;
        }

        if (array_intersect($changed, self::values(self::OWNER_ONLY)) !== [] && ! $actor->hasRole(Role::Owner->value)) {
            throw ValidationException::withMessages(['roles' => __('identity.owner_only_roles')]);
        }

        if ($target !== null && $target->is($actor) && array_intersect($added, self::values(self::PROTECTED)) !== []) {
            throw ValidationException::withMessages(['roles' => __('identity.no_self_protected_roles')]);
        }

        if ($actor->can(Permission::RolesManage->value)) {
            return;
        }

        $allowed = [];

        if ($actor->can(Permission::RolesGrantStorekeeper->value)) {
            $allowed[] = Role::Storekeeper->value;
        }

        if ($actor->hasRole(Role::Owner->value)) {
            array_push($allowed, ...self::values(self::OWNER_ONLY));
        }

        if (array_diff($changed, $allowed) !== []) {
            throw ValidationException::withMessages(['roles' => __('identity.roles_outside_your_right')]);
        }
    }

    /**
     * @param  list<string>  $old
     * @param  list<string>  $new
     * @return array{added: list<string>, removed: list<string>}
     */
    public static function protectedChanges(array $old, array $new): array
    {
        $protected = self::values(self::PROTECTED);

        return [
            'added' => array_values(array_intersect(array_diff($new, $old), $protected)),
            'removed' => array_values(array_intersect(array_diff($old, $new), $protected)),
        ];
    }

    /**
     * @param  list<Role>  $roles
     * @return list<string>
     */
    private static function values(array $roles): array
    {
        return array_map(fn (Role $role): string => $role->value, $roles);
    }
}
