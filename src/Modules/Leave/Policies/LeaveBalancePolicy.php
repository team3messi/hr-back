<?php

declare(strict_types=1);

namespace Modules\Leave\Policies;

use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Shared\Services\OwnRecordGuard;

/**
 * Leave balances, entitlement overrides and quotes of one employee:
 *  - view: the employee, their department manager (whole subtree), leave.view_all (hr, administration);
 *  - manage (opening, adjustments, overrides): leave_balances.manage (hr);
 *  - team list: leave.view_all, or any department manager (limited to their subtree, D4);
 *  - quote: the employee, their department manager (on-behalf, D4) or leave.record_any_date (hr).
 */
final class LeaveBalancePolicy
{
    public const string VIEW = 'leave.balances.view';

    public const string MANAGE = 'leave.balances.manage';

    public const string VIEW_TEAM = 'leave.balances.view-team';

    public const string QUOTE = 'leave.quote';

    /** V53: the employee's own year-end choice (carry over or payout). */
    public const string CHOOSE_YEAR_END = 'leave.year-end.choose';

    /** V53: HR's list of year-end payouts. */
    public const string VIEW_PAYOUTS = 'leave.payouts.view';

    public function view(User $user, Employee $employee): bool
    {
        return $user->employee_id === $employee->id
            || $user->can(Permission::LeaveViewAll->value)
            || $this->isManagerOf($user, $employee);
    }

    /** Security audit G-10 / H-04: never one's own balance (another HR member, or the CEO / Deputy when none exists). */
    public function manage(User $user, Employee $employee): bool
    {
        return OwnRecordGuard::mayActOn($user, $employee, Permission::LeaveBalancesManage);
    }

    /** Only the employee themself chooses, never on someone else's behalf. */
    public function chooseYearEnd(User $user, Employee $employee): bool
    {
        return $user->employee_id === $employee->id;
    }

    public function viewPayouts(User $user): bool
    {
        return $user->can(Permission::LeaveBalancesManage->value);
    }

    public function viewTeam(User $user): bool
    {
        return $user->can(Permission::LeaveViewAll->value) || ($user->employee?->managedDepartments()->exists() ?? false);
    }

    public function quote(User $user, Employee $employee): bool
    {
        return $user->employee_id === $employee->id
            || $user->can(Permission::LeaveRecordAnyDate->value)
            || $this->isManagerOf($user, $employee);
    }

    private function isManagerOf(User $user, Employee $employee): bool
    {
        return $user->employee?->isManagerOf($employee) ?? false;
    }
}
