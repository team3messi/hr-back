<?php

declare(strict_types=1);

namespace Modules\Notifications;

use Modules\Employees\Models\Employee;
use Modules\Organization\Models\Department;
use Modules\Workflow\Services\ApproverResolver;

/**
 * The employee's current manager for notifications: the nearest USABLE manager up the department tree who is not
 * the employee themselves (a manager's own events go to the parent department's manager). Usable = an active
 * employee with an active account, the same rule as the approval engine (ApproverResolver::isUsable).
 */
final readonly class CurrentManager
{
    public function __construct(private ApproverResolver $resolver) {}

    public function of(Employee $employee): ?Employee
    {
        $department = $employee->department;
        $visited = [];

        while ($department instanceof Department && ! isset($visited[$department->id])) {
            $visited[$department->id] = true;
            $manager = $department->manager;

            if ($manager instanceof Employee && $manager->id !== $employee->id && $this->resolver->isUsable($manager)) {
                return $manager;
            }

            $department = $department->parent;
        }

        return null;
    }
}
