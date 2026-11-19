<?php

declare(strict_types=1);

namespace Modules\Performance\Services;

use Modules\Employees\Models\Employee;
use Modules\Organization\Models\Department;

/**
 * Who evaluates an employee (M2), from the department they're in on the month's last day:
 *  - staff: their department's manager; a department without a (usable) manager → the nearest ancestor's manager;
 *  - a manager of their own department: the parent department's manager (walking up the same way);
 *  - nobody above (a top-level manager): null = Administration (performance.manage) evaluates them.
 * A manager is never their own evaluator; a usable manager is an active employee.
 */
final class EvaluatorResolver
{
    public function evaluatorFor(Employee $employee): ?Employee
    {
        $department = $employee->department;
        $visited = [];

        while ($department instanceof Department && ! isset($visited[$department->id])) {
            $visited[$department->id] = true;
            $manager = $department->manager;

            if ($manager !== null && $manager->id !== $employee->id && $manager->isActive()) {
                return $manager;
            }

            $department = $department->parent;
        }

        return null;
    }
}
