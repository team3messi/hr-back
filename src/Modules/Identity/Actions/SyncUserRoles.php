<?php

declare(strict_types=1);

namespace Modules\Identity\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;

/**
 * Replaces a user's roles.
 *
 * - The `employee` role belongs exactly to users linked to an employee record (Q4).
 * - The last active system_admin can never lose that role (S11).
 */
final readonly class SyncUserRoles
{
    public function __construct(private AuditLogger $audit) {}

    /** @param list<string> $roles */
    public function handle(User $user, array $roles): User
    {
        $hasEmployeeRole = in_array(Role::Employee->value, $roles, true);

        if ($user->employee_id !== null && ! $hasEmployeeRole) {
            throw ValidationException::withMessages(['roles' => __('identity.employee_role_required')]);
        }

        if ($user->employee_id === null && $hasEmployeeRole) {
            throw ValidationException::withMessages(['roles' => __('identity.employee_role_not_allowed')]);
        }

        return DB::transaction(function () use ($user, $roles): User {
            $old = array_values(array_filter($user->getRoleNames()->all(), is_string(...)));

            if ($this->wouldRemoveLastSystemAdmin($user, $old, $roles)) {
                throw ValidationException::withMessages(['roles' => __('identity.last_system_admin')]);
            }

            $user->syncRoles($roles);

            sort($old);
            $new = $roles;
            sort($new);

            if ($old !== $new) {
                $this->audit->record(AuditAction::RolesChanged, $user, old: ['roles' => $old], new: ['roles' => $new]);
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
