<?php

declare(strict_types=1);

use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;

/*
| Helpers for the Organization and Employees feature tests. Prefixed `w2` to avoid
| clashing with other test files' global functions.
*/

if (! function_exists('userWithRoles')) {
    /**
     * A logged-in-ready account with the given roles. With an employee record (and the `employee` role)
     * unless $withEmployee is false (e.g. system_admin / owner accounts).
     *
     * @param  list<Role>  $roles
     */
    function userWithRoles(array $roles = [], ?Employee $employee = null, bool $withEmployee = true): User
    {
        if ($withEmployee) {
            $employee ??= Employee::factory()->create();
            $user = User::factory()->forEmployee($employee)->create();
            $user->assignRole(Role::Employee->value);
        } else {
            $user = User::factory()->create();
        }

        foreach ($roles as $role) {
            $user->assignRole($role->value);
        }

        return $user;
    }

    /** Makes the employee the manager of the department; returns the department. */
    function makeDepartmentManager(Employee $employee, Department $department): Department
    {
        $department->update(['manager_employee_id' => $employee->id]);

        return $department;
    }

    /**
     * Every role except those listed, as users (for "403 for every other role" tests).
     *
     * @param  list<Role>  $allowed
     * @return array<string, Role>
     */
    function rolesExcept(array $allowed): array
    {
        $roles = [];
        foreach (Role::cases() as $role) {
            if (! in_array($role, $allowed, true)) {
                $roles[$role->value] = $role;
            }
        }

        return $roles;
    }
}
