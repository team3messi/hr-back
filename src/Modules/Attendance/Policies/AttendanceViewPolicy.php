<?php

declare(strict_types=1);

namespace Modules\Attendance\Policies;

use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;

/**
 * Attendance visibility (T6): the employee (own), a department manager (whole subtree, automatic) and
 * attendance.view_all (hr, administration, ceo, deputy_ceo). Manual punches: attendance.manage (hr).
 * Registered as named abilities by CorrectionRegistrar (the punch / day models are shared by several features).
 */
final class AttendanceViewPolicy
{
    public const string VIEW_EMPLOYEE = 'attendance.view-employee';

    public const string VIEW_DEPARTMENT = 'attendance.view-department';

    public const string MANAGE_PUNCHES = 'attendance.manage-punches';

    public function viewEmployee(User $user, Employee $employee): bool
    {
        return $user->employee_id === $employee->id
            || $user->can(Permission::AttendanceViewAll->value)
            || ($user->employee?->isManagerOf($employee) ?? false);
    }

    public function viewDepartment(User $user, Department $department): bool
    {
        return $user->can(Permission::AttendanceViewAll->value)
            || in_array($department->id, $user->employee?->managedDepartmentSubtreeIds() ?? [], true);
    }

    public function managePunches(User $user): bool
    {
        return $user->can(Permission::AttendanceManage->value);
    }
}
