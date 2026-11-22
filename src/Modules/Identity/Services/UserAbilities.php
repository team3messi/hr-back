<?php

declare(strict_types=1);

namespace Modules\Identity\Services;

use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\PasswordResetRequestStatus;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\PasswordResetRequest;
use Modules\Identity\Models\User;

/**
 * F3 flags of an account (PHASE_10_PLAN §2, §6b): each one answers "would this endpoint succeed for this viewer on
 * this account now", using the same policies and guards as the endpoints. Never depends on a request body (M-3): the
 * `roles` flag is true when at least one role change the viewer may make on this account is allowed.
 */
final readonly class UserAbilities
{
    public function __construct(private RoleGrantGuard $guard) {}

    /** @return array{activate: bool, deactivate: bool, temporary_password: bool, roles: bool} */
    public function for(User $viewer, User $target): array
    {
        $status = $viewer->is_active && Gate::forUser($viewer)->allows('changeStatus', $target);

        return [
            // An active account: an idempotent 200 (M-4); a terminated employee's account can't be activated (422).
            'activate' => $status && ! $this->employeeTerminated($target),
            'deactivate' => $status && ! ($target->is_active && $target->hasRole(Role::SystemAdmin->value) && $this->lastActiveSystemAdmin($target)),
            'temporary_password' => $viewer->is_active && Gate::forUser($viewer)->allows('issueTemporaryPassword', $target) && $this->temporaryPasswordPossible($viewer, $target),
            'roles' => $this->mayChangeSomeRole($viewer, $target),
        ];
    }

    /**
     * Owner (2026-11-22): the CEO and the Deputy CEO get a read-only view of exactly the accounts they may act on
     * (V6 role grants, V7 status / temporary password); never their own.
     */
    public function executiveMayView(User $viewer, User $target): bool
    {
        return $viewer->is_active && ! $viewer->is($target)
            && $viewer->hasRole([Role::Ceo->value, Role::DeputyCeo->value])
            && (AccountAuthority::may($viewer, $target) || $this->mayChangeSomeRole($viewer, $target));
    }

    private function temporaryPasswordPossible(User $viewer, User $target): bool
    {
        $sensitive = $this->isSensitive($target);

        if (! $sensitive && $target->last_login_at === null && $target->must_change_password) {
            return true; // a brand-new ordinary account: a one-time password
        }

        if ($target->email === null || $target->email === '') {
            // H-29: a sensitive account without an email → 422; otherwise a two-person request, one pending at a time.
            // M-1: only the viewer's OWN pending request (one they see) turns the flag off; another member's request is
            // invisible to them, so it never shows in their flags (the endpoint then answers a generic 422).
            return ! $sensitive && ! PasswordResetRequest::query()->where('user_id', $target->id)
                ->where('status', PasswordResetRequestStatus::Pending)->where('requested_by_user_id', $viewer->id)->exists();
        }

        // A reset link goes only to an active account, and not within 72 h of an email change (G-41).
        return $target->is_active && ! EmailChange::resetBlocked($target);
    }

    public function mayChangeSomeRole(User $viewer, User $target): bool
    {
        if (! $viewer->is_active || $viewer->is($target) || ! RoleGrantGuard::mayUseRoleEndpoint($viewer)) {
            return false;
        }

        /** @var list<string> $old */
        $old = array_values(array_filter($target->getRoleNames()->all(), is_string(...)));

        foreach (RoleGrantGuard::grantableBy($viewer) as $role) {
            $new = in_array($role, $old, true) ? array_values(array_diff($old, [$role])) : [...$old, $role];

            if ($this->roleSetAllowed($viewer, $target, $old, $new)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The checks of SyncUserRoles, without writing.
     *
     * @param  list<string>  $old
     * @param  list<string>  $new
     */
    private function roleSetAllowed(User $viewer, User $target, array $old, array $new): bool
    {
        if (in_array(Role::Employee->value, $new, true) !== ($target->employee_id !== null)) {
            return false; // linked accounts keep `employee`; accounts without an employee never get it
        }

        try {
            $this->guard->check($viewer, $target, $old, $new);
            RoleGrantGuard::checkAccountType($target, $new);
            RoleGrantGuard::checkSeats($target, $new);
        } catch (ValidationException) {
            return false;
        }

        $losesAdmin = in_array(Role::SystemAdmin->value, $old, true) && ! in_array(Role::SystemAdmin->value, $new, true);

        return ! ($losesAdmin && $target->is_active && $this->lastActiveSystemAdmin($target));
    }

    private function isSensitive(User $target): bool
    {
        return RoleGrantGuard::protectedChanges([], array_values(array_filter($target->getRoleNames()->all(), is_string(...))))['added'] !== [];
    }

    private function employeeTerminated(User $target): bool
    {
        if ($target->employee_id === null) {
            return false;
        }

        $employee = Employee::query()->withTrashed()->find($target->employee_id);

        return ! $employee instanceof Employee || $employee->trashed() || $employee->status === EmployeeStatus::Terminated;
    }

    private function lastActiveSystemAdmin(User $target): bool
    {
        return ! User::query()->role(Role::SystemAdmin->value)->where('is_active', true)->whereKeyNot($target->id)->exists();
    }
}
