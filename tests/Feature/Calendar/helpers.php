<?php

declare(strict_types=1);

/*
| Helpers shared by the Calendar and Documents feature tests.
| Loaded with require_once from each test file; prefixed to avoid global name clashes.
*/

use Laravel\Sanctum\Sanctum;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;

if (! function_exists('userWithRoleList')) {
    /** A user with an employee record, the `employee` role plus the given roles. */
    function userWithRoleList(Role ...$roles): User
    {
        $user = User::factory()->forEmployee(Employee::factory()->create())->create();
        $user->assignRole([Role::Employee->value, ...array_map(fn (Role $role): string => $role->value, $roles)]);

        return $user;
    }

    /** A plain employee user who is the manager of $department (and so of its whole subtree). */
    function managerUserOf(Department $department): User
    {
        $user = userWithRoleList();
        $department->update(['manager_employee_id' => $user->employee_id]);

        return $user;
    }

    function actingAsUser(User $user): User
    {
        Sanctum::actingAs($user);

        return $user;
    }

    /** Every role that has no special rights on calendar/documents management. @return array<string, array{Role}> */
    function plainRoles(): array
    {
        return [
            'employee' => [Role::Employee],
            'ceo' => [Role::Ceo],
            'system_admin' => [Role::SystemAdmin],
        ];
    }
}
