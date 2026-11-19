<?php

declare(strict_types=1);

/*
| Helpers shared by the Calendar and Documents feature tests (worker 3).
| Loaded with require_once from each test file; prefixed to avoid global name clashes.
*/

use Laravel\Sanctum\Sanctum;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;

if (! function_exists('w3User')) {
    /** A user with an employee record, the `employee` role plus the given roles. */
    function w3User(Role ...$roles): User
    {
        $user = User::factory()->forEmployee(Employee::factory()->create())->create();
        $user->assignRole([Role::Employee->value, ...array_map(fn (Role $role): string => $role->value, $roles)]);

        return $user;
    }

    /** A plain employee user who is the manager of $department (and so of its whole subtree). */
    function w3ManagerOf(Department $department): User
    {
        $user = w3User();
        $department->update(['manager_employee_id' => $user->employee_id]);

        return $user;
    }

    function w3ActingAs(User $user): User
    {
        Sanctum::actingAs($user);

        return $user;
    }

    /** Every role that has no special rights on calendar/documents management. @return array<string, array{Role}> */
    function w3PlainRoles(): array
    {
        return [
            'employee' => [Role::Employee],
            'ceo' => [Role::Ceo],
            'auditor' => [Role::Auditor],
            'system_admin' => [Role::SystemAdmin],
            'owner' => [Role::Owner],
        ];
    }
}
