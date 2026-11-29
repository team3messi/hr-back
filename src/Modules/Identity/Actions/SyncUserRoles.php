<?php

declare(strict_types=1);

namespace Modules\Identity\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Enums\Role;
use Modules\Identity\Events\ProtectedRolesChanged;
use Modules\Identity\Models\User;
use Modules\Identity\Services\RoleGrantGuard;
use Modules\Identity\Services\SensitiveGrant;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;

/**
 * Replaces a user's roles.
 *
 * - The `employee` role belongs exactly to users linked to an employee record (Q4).
 * - The last active system_admin can never lose that role (S11).
 * - Who may change which role: RoleGrantGuard (V6 CEO-only sensitive roles, never one's own account, V20 seats).
 */
final readonly class SyncUserRoles
{
    public function __construct(private AuditLogger $audit, private RoleGrantGuard $guard, private SensitiveGrant $sensitiveGrant) {}

    /** @param list<string> $roles */
    public function handle(User $user, array $roles, ?User $actor = null): User
    {
        $hasEmployeeRole = in_array(Role::Employee->value, $roles, true);

        if ($user->employee_id !== null && ! $hasEmployeeRole) {
            throw ValidationException::withMessages(['roles' => __('identity.employee_role_required')]);
        }

        if ($user->employee_id === null && $hasEmployeeRole) {
            throw ValidationException::withMessages(['roles' => __('identity.employee_role_not_allowed')]);
        }

        return DB::transaction(function () use ($user, $roles, $actor): User {
            // Lock the target so two concurrent role changes are checked one after the other.
            User::query()->whereKey($user->id)->lockForUpdate()->first();
            $user->unsetRelation('roles');
            $old = array_values(array_filter($user->getRoleNames()->all(), is_string(...)));

            if ($actor !== null) {
                $this->guard->check($actor, $user, $old, $roles);
            }

            RoleGrantGuard::checkAccountType($user, $roles); // after the right checks: who may act comes first

            if ($this->wouldRemoveLastSystemAdmin($user, $old, $roles)) {
                throw ValidationException::withMessages(['roles' => __('identity.last_system_admin')]);
            }

            RoleGrantGuard::checkSeats($user, $roles);
            RoleGrantGuard::assign(fn () => $user->syncRoles($roles)); // a concurrent seat grant → 422, not 500

            sort($old);
            $new = $roles;
            sort($new);

            if ($old !== $new) {
                $this->audit->record(AuditAction::RolesChanged, $user, old: ['roles' => $old], new: ['roles' => $new]);

                $protected = RoleGrantGuard::protectedChanges($old, $new);

                if ($protected['added'] !== [] || $protected['removed'] !== []) {
                    ProtectedRolesChanged::dispatch($user->id, $protected['added'], $protected['removed'], $actor?->id);
                }

                // V40: a newly granted sensitive role signs the holder out everywhere (password kept); G-41: no pending email change.
                if ($protected['added'] !== []) {
                    $this->sensitiveGrant->secure($user);
                }
            }

            return $user->load(['roles', 'employee']);
        });
    }

    /**
     * @param  list<string>  $old
     * @param  list<string>  $new
     */
    private function wouldRemoveLastSystemAdmin(User $user, array $old, array $new): bool
    {
        $admin = Role::SystemAdmin->value;

        if (! $user->is_active || ! in_array($admin, $old, true) || in_array($admin, $new, true)) {
            return false;
        }

        // Lock the active system admins so two concurrent removals cannot both pass.
        $activeAdmins = User::query()->role($admin)->where('is_active', true)->lockForUpdate()->pluck('id');

        return $activeAdmins->reject(fn (string $id): bool => $id === $user->id)->isEmpty();
    }
}
