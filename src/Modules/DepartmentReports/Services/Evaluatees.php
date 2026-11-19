<?php

declare(strict_types=1);

namespace Modules\DepartmentReports\Services;

use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Models\Employee;
use Modules\Organization\Models\Department;

/**
 * Before the cycle opens (month-end alert): who a manager will evaluate (M2): the active direct staff of the
 * departments they manage (not themselves), plus the staff of manager-less sub-departments below them.
 */
final class Evaluatees
{
    /** Departments whose evaluator will be this department's manager: itself + manager-less descendants. */
    public function countFor(Department $department, string $managerEmployeeId): int
    {
        $departments = [$department->id];
        $queue = [$department->id];

        while ($queue !== []) {
            $children = Department::query()->whereIn('parent_id', $queue)->where('is_active', true)->get(['id', 'manager_employee_id']);
            $queue = [];

            foreach ($children as $child) {
                if ($child->manager_employee_id === null || ! $this->isActive($child->manager_employee_id)) {
                    $departments[] = $child->id;
                    $queue[] = $child->id;
                }
            }
        }

        return Employee::query()
            ->whereIn('department_id', $departments)
            ->where('status', EmployeeStatus::Active)
            ->whereKeyNot($managerEmployeeId)
            ->count();
    }

    public function isActive(string $employeeId): bool
    {
        return Employee::query()->whereKey($employeeId)->where('status', EmployeeStatus::Active)->exists();
    }
}
