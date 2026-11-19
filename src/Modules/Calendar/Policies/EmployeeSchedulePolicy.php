<?php

declare(strict_types=1);

namespace Modules\Calendar\Policies;

use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;

/**
 * Who may see an employee's resolved schedule: the employee themselves, their department
 * manager (whole subtree, S4) or anyone with schedules.view_all.
 */
final class EmployeeSchedulePolicy
{
    public const string ABILITY = 'calendar.view-employee-schedule';

    public function view(User $user, Employee $employee): bool
    {
        if ($user->employee_id === $employee->id || $user->can(Permission::SchedulesViewAll->value)) {
            return true;
        }

        return $user->employee?->isManagerOf($employee) ?? false;
    }
}
