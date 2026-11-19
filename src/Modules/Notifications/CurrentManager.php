<?php

declare(strict_types=1);

namespace Modules\Notifications;

use Modules\Employees\Models\Employee;
use Modules\Organization\Models\Department;

/**
 * The employee's current manager for notifications: the nearest manager up the department tree who is not the
 * employee themselves (a manager's own events go to the parent department's manager).
 */
final class CurrentManager
{
    public function of(Employee $employee): ?Employee
    {
        $department = $employee->department;
        $visited = [];

        while ($department instanceof Department && ! isset($visited[$department->id])) {
            $visited[$department->id] = true;
            $manager = $department->manager;

            if ($manager instanceof Employee && $manager->id !== $employee->id) {
                return $manager;
            }

            $department = $department->parent;
        }

        return null;
    }
}
