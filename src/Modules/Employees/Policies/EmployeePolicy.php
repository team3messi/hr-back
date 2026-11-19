<?php

declare(strict_types=1);

namespace Modules\Employees\Policies;

use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;

/**
 * Employee profiles (matrix, section 4):
 * - `employees.view_all` → every employee;
 * - department manager (automatic) → employees of their departments' whole subtree (S4);
 * - everyone → their own record;
 * - `employees.manage` → create / edit / terminate / upload photo.
 */
final class EmployeePolicy
{
    /** The employee list: view_all, or a department manager (scoped to the subtree by the query). */
    public function viewAny(User $user): bool
    {
        if ($user->can(Permission::EmployeesViewAll->value)) {
            return true;
        }

        return $user->employee !== null && $user->employee->managedDepartments()->exists();
    }

    public function view(User $user, Employee $employee): bool
    {
        if ($user->employee_id === $employee->id || $user->can(Permission::EmployeesViewAll->value)) {
            return true;
        }

        return $user->employee?->isManagerOf($employee) ?? false;
    }

    public function create(User $user): bool
    {
        return $user->can(Permission::EmployeesManage->value);
    }

    public function update(User $user): bool
    {
        return $user->can(Permission::EmployeesManage->value);
    }
}
