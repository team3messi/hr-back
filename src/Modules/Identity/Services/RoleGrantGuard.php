<?php

declare(strict_types=1);

namespace Modules\Identity\Services;

use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;

/**
 * Who may change which roles (V6):
 *
 * - SENSITIVE roles (ceo, deputy_ceo, hr, system_admin): granted / removed by an active CEO or an active system
 *   admin (V48, owner decision: the system admin gives everything, supersedes V6/V8), never on one's own account.
 * - storekeeper: HR (roles.grant_storekeeper), the CEO or the system admin; employee: roles.manage.
 * - The executive seats (ceo, deputy_ceo) may now also be moved through the API by those two (V48); the seat rules
 *   below (one holder each, never the same person) still hold.
 * - system_admin never together with hr, ceo or deputy_ceo (H-05, H-20).
 * - Combination rule: nobody holds ceo or deputy_ceo together with hr (one account would see every complaint level).
 * - V20 seats: ONE CEO and ONE Deputy CEO, never the same person. The database enforces it (`executive_seats`, a
 *   trigger on model_has_roles); checkSeats() gives the friendly 422 first and assign() maps a lost race to the same.
 * - V21: nobody changes the roles of their OWN account (any role, incl. storekeeper).
 */
final class RoleGrantGuard
{
    /** Roles whose grant or removal is CEO-only and announced to the CEO and the Deputy CEO (V6, V9). */
    public const array PROTECTED = [Role::Ceo, Role::DeputyCeo, Role::Hr, Role::SystemAdmin];

    /** The two executive seats (V20): one holder each, never the same person. */
    public const array SEATS = ['ceo', 'deputy_ceo'];

    public static function mayUseRoleEndpoint(User $actor): bool
    {
        return $actor->can(Permission::RolesManage->value)
            || $actor->can(Permission::RolesGrantStorekeeper->value)
            || self::isActiveCeo($actor);
    }

    public static function isActiveCeo(User $user): bool
    {
        return $user->is_active && $user->hasRole(Role::Ceo->value);
    }

    /** V48: whoever may change the protected roles and the sensitive permissions: an active CEO or system admin. */
    public static function isPrivileged(User $user): bool
    {
        return self::isActiveCeo($user) || self::isActiveSystemAdmin($user);
    }

    /** V39: an active system admin may create other system admin accounts (POST users). */
    public static function isActiveSystemAdmin(User $user): bool
    {
        return $user->is_active && $user->hasRole(Role::SystemAdmin->value);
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

        if ($changed !== [] && $target !== null && $target->is($actor)) {
            throw ValidationException::withMessages(['roles' => __('identity.no_self_protected_roles')]);
        }

        self::checkCombination($new);

        if ($changed === []) {
            return;
        }

        $sensitive = array_values(array_intersect($changed, self::values(self::PROTECTED)));

        if ($sensitive !== []) {
            if (! self::isPrivileged($actor)) {
                throw ValidationException::withMessages(['roles' => __('identity.ceo_only_roles')]);
            }
        }

        if (array_diff($changed, self::grantableBy($actor)) !== []) {
            throw ValidationException::withMessages(['roles' => __('identity.roles_outside_your_right')]);
        }
    }

    /**
     * The roles $actor may grant or remove on OTHER accounts.
     *
     * @return list<string>
     */
    public static function grantableBy(User $actor): array
    {
        $allowed = self::isPrivileged($actor) ? [...self::values(self::PROTECTED), Role::Storekeeper->value] : [];

        // H-09: storekeeper only by HR (roles.grant_storekeeper) and the CEO; no longer by the system admin.
        if ($actor->can(Permission::RolesGrantStorekeeper->value)) {
            $allowed[] = Role::Storekeeper->value;
        }

        if ($actor->can(Permission::RolesManage->value)) {
            $allowed[] = Role::Employee->value;
        }

        return array_values(array_unique($allowed));
    }

    /**
     * Combination rule (V6): ceo / deputy_ceo never together with hr.
     *
     * @param  list<string>  $roles
     *
     * @throws ValidationException
     */
    public static function checkCombination(array $roles): void
    {
        $executive = array_values(array_intersect($roles, self::SEATS));

        if (count(array_unique($executive)) > 1) {
            throw ValidationException::withMessages(['roles' => __('identity.executive_roles_combined')]);
        }

        if ($executive !== [] && in_array(Role::Hr->value, $roles, true)) {
            throw ValidationException::withMessages(['roles' => __('identity.roles_combination')]);
        }

        // H-05 / H-20 (G-08a, G-41 B): the system admin role is never stacked with hr or an executive seat (one account
        // would hold the platform AND the people / decision powers).
        if (in_array(Role::SystemAdmin->value, $roles, true)
            && array_intersect($roles, [Role::Hr->value, ...self::SEATS]) !== []) {
            throw ValidationException::withMessages(['roles' => __('identity.admin_combination')]);
        }

        // Review fix: storekeeper is an operational role, never on a sensitive account.
        if (in_array(Role::Storekeeper->value, $roles, true) && array_intersect($roles, self::values(self::PROTECTED)) !== []) {
            throw ValidationException::withMessages(['roles' => __('identity.storekeeper_on_sensitive')]);
        }
    }

    /**
     * Review fix: an account without an employee record may hold ONLY system_admin (no puppet storekeeper, no
     * employee-less CEO / Deputy escaping the party and subject checks).
     *
     * @param  list<string>  $roles
     *
     * @throws ValidationException
     */
    public static function checkAccountType(User $target, array $roles): void
    {
        if ($target->employee_id === null && array_diff($roles, [Role::SystemAdmin->value]) !== []) {
            throw ValidationException::withMessages(['roles' => __('identity.role_requires_employee')]);
        }
    }

    /**
     * V20: a seat in $roles that another account already holds → 422 (remove it there first).
     *
     * @param  list<string>  $roles
     *
     * @throws ValidationException
     */
    public static function checkSeats(User $target, array $roles): void
    {
        $seats = array_intersect($roles, self::SEATS);

        // A seat is held by a PERSON: an active account linked to an active employee (the DB enforces the link too).
        if ($seats !== [] && ! ($target->employee_id !== null && $target->employee?->isActive() === true)) {
            throw ValidationException::withMessages(['roles' => __('identity.executive_requires_employee')]);
        }

        foreach ($seats as $seat) {
            $taken = DB::table('executive_seats')->where('seat', $seat)->where('user_uuid', '!=', $target->id)->exists();

            if ($taken) {
                throw ValidationException::withMessages(['roles' => __('identity.ceo_seat_taken', ['role' => __("identity.roles.{$seat}")])]);
            }
        }
    }

    /**
     * Runs a role write; a seat lost to a concurrent grant (the database's unique violation) becomes the same 422.
     * Must run inside its own transaction / savepoint: PostgreSQL aborts it on the violation.
     *
     * @template T
     *
     * @param  Closure(): T  $write
     * @return T
     *
     * @throws ValidationException
     */
    public static function assign(Closure $write): mixed
    {
        try {
            return DB::transaction($write);
        } catch (QueryException $e) {
            $key = self::seatViolation($e);

            if ($key === null) {
                throw $e;
            }

            throw ValidationException::withMessages(['roles' => __($key, ['role' => __('identity.roles.ceo').' / '.__('identity.roles.deputy_ceo')])]);
        }
    }

    /** The message key for a seat rule the database refused (by constraint name), or null for any other error. */
    public static function seatViolation(QueryException $e): ?string
    {
        $message = $e->getMessage();

        // The trigger's RAISE carries its constraint name outside the message text, so it is matched by its words;
        // unique violations name their constraint in the message.
        return match (true) {
            str_contains($message, 'executive_seats_requires_employee'), str_contains($message, 'requires an account linked to an employee') => 'identity.executive_requires_employee',
            str_contains($message, 'executive_seats_holder_employee_locked'), str_contains($message, 'employee link of an executive seat holder') => 'identity.executive_holder_employee_locked',
            str_contains($message, 'executive_seats_user_uuid_key'), str_contains($message, 'executive_seats_employee_id_key') => 'identity.executive_roles_combined',
            str_contains($message, 'executive_seats_pkey') => 'identity.ceo_seat_taken',
            default => null,
        };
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
