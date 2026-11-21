<?php

declare(strict_types=1);

namespace Modules\Contracts\Services;

use Illuminate\Database\Eloquent\Builder;
use Modules\Contracts\Models\ContractRenewalCase;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;

/**
 * Who sees and acts on a contract-renewal case (§14, G2, V3, owner 2026-11-21). The one rule: **the subject never
 * takes part in their own case** (not even viewing it here; they're informed by HR).
 *  - HR (contracts.renewals.manage) prepares: view, recommend, inform. HR never decides.
 *  - The decision: contracts.renewals.decide (the Deputy CEO), except a case about the Deputy CEO, which only the
 *    CEO decides, and a case about the CEO, which only the Deputy CEO SEAT holder decides (the role, not just the
 *    permission).
 *  - The CEO sees only the cases they decide (those about a Deputy CEO).
 *  - V20: when the deciding seat is vacant (no active holder), the case stays pending: it is NEVER handed to the
 *    other seat, and no delegate can decide (renewals are not on the approval engine; only the roles above count).
 * Department managers have no access.
 */
final class RenewalAccess
{
    public function canView(User $user, ContractRenewalCase $case): bool
    {
        return ! $this->isSubject($user, $case)
            && ($user->can(Permission::ContractRenewalsManage->value) || $this->canDecide($user, $case, ignoreStatus: true));
    }

    public function canPrepare(User $user, ContractRenewalCase $case): bool
    {
        return ! $this->isSubject($user, $case) && $user->can(Permission::ContractRenewalsManage->value);
    }

    public function canDecide(User $user, ContractRenewalCase $case, bool $ignoreStatus = false): bool
    {
        // Never the subject; never HR (V3/V18), whatever permissions the hr role may be given later.
        if (! $user->is_active || $this->isSubject($user, $case) || $user->hasRole(Role::Hr->value)) {
            return false;
        }

        return match (true) {
            $this->subjectIsDeputy($case) => $user->hasRole(Role::Ceo->value),
            $this->subjectIsCeo($case) => $user->hasRole(Role::DeputyCeo->value), // the seat, not just the permission
            default => $user->can(Permission::ContractRenewalsDecide->value),
        };
    }

    /** May list renewal cases at all. */
    public function canList(User $user): bool
    {
        return $user->can(Permission::ContractRenewalsManage->value)
            || $user->can(Permission::ContractRenewalsDecide->value)
            || $user->hasRole(Role::Ceo->value);
    }

    /**
     * @param  Builder<ContractRenewalCase>  $query
     * @return Builder<ContractRenewalCase>
     */
    public function visibleTo(Builder $query, User $user): Builder
    {
        $query->when($user->employee_id !== null, fn (Builder $q) => $q->where('employee_id', '!=', $user->employee_id));

        if ($user->can(Permission::ContractRenewalsManage->value)) {
            return $query;
        }

        $holdersOf = fn (Role $role) => fn (Builder $q) => $q->whereIn('employee_id', User::role($role->value)->whereNotNull('employee_id')->select('employee_id'));
        $deputyCases = $holdersOf(Role::DeputyCeo);
        $ceoCases = $holdersOf(Role::Ceo);

        return match (true) {
            $user->hasRole(Role::Ceo->value) => $query->where($deputyCases),
            $user->hasRole(Role::DeputyCeo->value) => $query->whereNot($deputyCases),
            $user->can(Permission::ContractRenewalsDecide->value) => $query->whereNot($deputyCases)->whereNot($ceoCases),
            default => $query->whereRaw('false'),
        };
    }

    /**
     * Who decides this case: the Deputy CEO(s), or the CEO(s) for a Deputy CEO's case; never the subject.
     *
     * @return list<User>
     */
    public function deciders(ContractRenewalCase $case): array
    {
        $users = match (true) {
            $this->subjectIsDeputy($case) => User::role(Role::Ceo->value),
            $this->subjectIsCeo($case) => User::role(Role::DeputyCeo->value),
            default => User::permission(Permission::ContractRenewalsDecide->value),
        };

        return array_values($users->where('is_active', true)
            ->where(fn ($w) => $w->whereNull('employee_id')->orWhere('employee_id', '!=', $case->employee_id))
            ->get()->all());
    }

    /** @return list<User> HR (contracts.renewals.manage), never the subject. */
    public function preparers(ContractRenewalCase $case): array
    {
        return array_values(User::permission(Permission::ContractRenewalsManage->value)->where('is_active', true)
            ->where(fn ($w) => $w->whereNull('employee_id')->orWhere('employee_id', '!=', $case->employee_id))
            ->get()->all());
    }

    public function isSubject(User $user, ContractRenewalCase $case): bool
    {
        return $user->employee_id !== null && $user->employee_id === $case->employee_id;
    }

    public function subjectIsCeo(ContractRenewalCase $case): bool
    {
        return User::role(Role::Ceo->value)->where('employee_id', $case->employee_id)->exists();
    }

    public function subjectIsDeputy(ContractRenewalCase $case): bool
    {
        return User::role(Role::DeputyCeo->value)->where('employee_id', $case->employee_id)->exists();
    }
}
