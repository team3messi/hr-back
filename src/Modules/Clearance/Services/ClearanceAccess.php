<?php

declare(strict_types=1);

namespace Modules\Clearance\Services;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Modules\Clearance\Models\Clearance;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Who sees and acts on clearances (C1): active holders of clearance.manage (HR), never on their
 * own clearance; the CEO / the Deputy CEO only on a clearance for which no OTHER active clearance.manage holder exists
 * (C1, H-04: e.g. the last HR member's own clearance). Nobody else (department heads, the system admin, storekeepers).
 */
final class ClearanceAccess
{
    /** Gate ability (ClearanceRegistrar) for the `visible` middleware: may list it, or may act on it. */
    public const string VIEW = 'clearances.view';

    /** A clearance list / screen at all (GET clearances). */
    public function mayList(User $user): bool
    {
        return $this->isManager($user) || ($this->isExecutive($user) && $this->managersExcept(null)->doesntExist());
    }

    public function mayAct(User $user, Clearance $clearance): bool
    {
        if (! $user->is_active || ($user->employee_id !== null && $user->employee_id === $clearance->employee_id)) {
            return false;
        }

        if ($this->isManager($user)) {
            return true;
        }

        return $this->isExecutive($user) && $this->managersExcept($clearance->employee_id)->doesntExist();
    }

    /**
     * The clearances $user may see, as a constraint on a Clearance query.
     *
     * @param  Builder<Clearance>  $query
     * @return Builder<Clearance>
     */
    public function scope(Builder $query, User $user): Builder
    {
        if (! $user->is_active) {
            return $query->whereRaw('false');
        }

        if ($user->employee_id !== null) {
            $query->where('employee_id', '!=', $user->employee_id);
        }

        if ($this->isManager($user)) {
            return $query;
        }

        if (! $this->isExecutive($user)) {
            return $query->whereRaw('false');
        }

        // C1: only the clearances no other active manager can act on (no manager at all, or the last one's own).
        $managers = $this->managersExcept(null)->whereNotNull('employee_id')->pluck('employee_id')->all();
        $all = $this->managersExcept(null)->count();

        if ($all === 0) {
            return $query;
        }

        // Exactly one manager left, with an employee record: their own clearance only.
        return count($managers) === 1 && $all === 1 ? $query->where('employee_id', $managers[0]) : $query->whereRaw('false');
    }

    /**
     * 403 for someone without any clearance access; 404 for a clearance hidden from them (e.g. their own), so its
     * existence is not confirmed.
     */
    public function authorizeAct(User $user, Clearance $clearance): void
    {
        if (! $this->mayList($user) && ! $this->mayAct($user, $clearance)) {
            throw new AuthorizationException;
        }

        if (! $this->mayAct($user, $clearance)) {
            throw new NotFoundHttpException;
        }
    }

    /** @return list<User> who is told about a clearance (those who may act on it; never its subject) */
    public function actors(Clearance $clearance): array
    {
        $managers = $this->managersExcept($clearance->employee_id)->get()->all();

        if ($managers !== []) {
            return array_values($managers);
        }

        return array_values(User::role([Role::Ceo->value, Role::DeputyCeo->value])->where('is_active', true)->get()
            ->filter(fn (User $u): bool => $u->employee_id === null || $u->employee_id !== $clearance->employee_id)->all());
    }

    private function isManager(User $user): bool
    {
        return $user->is_active && $user->hasPermissionTo(Permission::ClearanceManage->value);
    }

    private function isExecutive(User $user): bool
    {
        return $user->is_active && $user->hasAnyRole([Role::Ceo->value, Role::DeputyCeo->value]);
    }

    /** @return Builder<User> active clearance.manage holders other than the account of employee $employeeId */
    private function managersExcept(?string $employeeId): Builder
    {
        return User::permission(Permission::ClearanceManage->value)->where('is_active', true)
            ->when($employeeId !== null, fn (Builder $q) => $q->where(fn (Builder $o) => $o->whereNull('employee_id')->orWhere('employee_id', '!=', $employeeId)));
    }
}
