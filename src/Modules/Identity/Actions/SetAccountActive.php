<?php

declare(strict_types=1);

namespace Modules\Identity\Actions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Identity\Events\AccountStatusChanged;
use Modules\Identity\Models\User;
use Modules\Identity\Services\AuthTokens;
use Modules\Identity\Services\RoleGrantGuard;

/**
 * Deactivates or (re)activates a login account. Audited through the model (is_active old/new).
 *
 * Every change runs under row locks on the target AND the actor (in id order), and re-checks there:
 *  - the actor is still active, and UserPolicy::changeStatus on the LOCKED target (roles as they are now);
 *  - never the last active system admin, never the last active owner (both locked, so two concurrent
 *    deactivations can't both pass);
 *  - deactivating logs out everywhere (access + refresh tokens); activating a terminated employee's account is refused;
 *  - accounts holding a protected role notify the owners and the CEO (after commit).
 * Employee termination uses deactivateForTermination(): the same guards, but the right to terminate replaces the
 * accounts.manage check, except that a ceo / owner account can only be closed by an active owner.
 */
final readonly class SetAccountActive
{
    public function __construct(private AuthTokens $tokens) {}

    public function handle(User $user, bool $active, User $actor): User
    {
        return DB::transaction(function () use ($user, $active, $actor): User {
            [$locked, $lockedActor] = $this->lock($user, $actor);

            if ($lockedActor === null || ! $lockedActor->is_active || Gate::forUser($lockedActor)->denies('changeStatus', $locked)) {
                throw new AuthorizationException;
            }

            return $this->apply($locked, $active, $lockedActor);
        });
    }

    /**
     * Closes the account of an employee being terminated, inside the caller's transaction.
     *
     * @throws AuthorizationException when the account holds ceo / owner and $actor isn't an active owner
     */
    public function deactivateForTermination(User $user, ?User $actor): void
    {
        DB::transaction(function () use ($user, $actor): void {
            [$locked, $lockedActor] = $this->lock($user, $actor);

            // Never on one's own account (as everywhere else): it would be irreversible (a terminated employee's account
            // can't be reactivated).
            if ($lockedActor !== null && $lockedActor->is($locked)) {
                throw new AuthorizationException(__('identity.cannot_change_own_status'));
            }

            if ($locked->hasRole([Role::Ceo->value, Role::Owner->value])
                && ! ($lockedActor !== null && $lockedActor->is_active && $lockedActor->hasRole(Role::Owner->value) && ! $lockedActor->is($locked))) {
                throw new AuthorizationException(__('identity.protected_account_owner_only'));
            }

            $this->apply($locked, false, $lockedActor);
        });
    }

    private function apply(User $locked, bool $active, ?User $actor): User
    {
        if ($locked->is_active === $active) {
            if (! $active) {
                $this->tokens->revokeAll($locked); // e.g. terminating an already disabled account: still no session left
            }

            return $locked->load(['roles', 'employee']);
        }

        if ($active && $locked->employee_id !== null && $this->employeeTerminated($locked->employee_id)) {
            throw ValidationException::withMessages(['user' => __('identity.account_employee_terminated')]);
        }

        if (! $active && $locked->hasRole(Role::SystemAdmin->value) && $this->isLastActive(Role::SystemAdmin, $locked)) {
            throw ValidationException::withMessages(['user' => __('identity.last_system_admin_deactivate')]);
        }

        if (! $active && $locked->hasRole(Role::Owner->value) && $this->isLastActive(Role::Owner, $locked)) {
            throw ValidationException::withMessages(['user' => __('identity.last_owner_deactivate')]);
        }

        $locked->update(['is_active' => $active]);

        if (! $active) {
            $this->tokens->revokeAll($locked);
        }

        $protected = array_values(array_intersect(
            array_values(array_filter($locked->getRoleNames()->all(), is_string(...))),
            array_map(fn (Role $role): string => $role->value, RoleGrantGuard::PROTECTED),
        ));

        if ($protected !== []) {
            AccountStatusChanged::dispatch($locked->id, $active, $protected, $actor?->id);
        }

        return $locked->load(['roles', 'employee']);
    }

    /**
     * Locks, in ONE id-ordered statement, the target, the actor and, when the target holds system_admin or owner, every
     * active holder of those roles (the last-holder guards lock them again later): no lock-order deadlock between two
     * admins / owners acting at the same time.
     *
     * @return array{0: User, 1: User|null}
     */
    private function lock(User $user, ?User $actor): array
    {
        $guarded = array_values(array_filter(
            [Role::SystemAdmin, Role::Owner],
            fn (Role $role): bool => $user->hasRole($role->value),
        ));

        /** @var list<string> $holders */
        $holders = $guarded === [] ? [] : User::query()
            ->role(array_map(fn (Role $role): string => $role->value, $guarded))
            ->where('is_active', true)
            ->pluck('id')
            ->all();

        $ids = array_values(array_unique([$user->id, ...array_filter([$actor?->id]), ...$holders]));
        sort($ids);
        $rows = User::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $locked = $rows->get($user->id);

        if (! $locked instanceof User) {
            throw (new ModelNotFoundException)->setModel(User::class, [$user->id]);
        }

        return [$locked, $actor === null ? null : $rows->get($actor->id)];
    }

    private function employeeTerminated(string $employeeId): bool
    {
        $employee = Employee::query()->withTrashed()->find($employeeId);

        return ! $employee instanceof Employee || $employee->trashed() || $employee->status === EmployeeStatus::Terminated;
    }

    /** Locks every active holder of $role so two concurrent deactivations can't both pass. */
    private function isLastActive(Role $role, User $user): bool
    {
        $active = User::query()->role($role->value)->where('is_active', true)->orderBy('id')->lockForUpdate()->pluck('id');

        return $active->reject(fn (string $id): bool => $id === $user->id)->isEmpty();
    }
}
