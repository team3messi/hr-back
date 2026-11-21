<?php

declare(strict_types=1);

use Database\Seeders\HrContentSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;

/*
| Letters tests (worker 4). Prefixed `ltr`.
|   D (manager M) · employee E · colleague Q      HR: H (hr) · Deputy CEO: A · CEO: C · other department's manager: OM
*/

if (! function_exists('ltrOrg')) {
    /** @return array<string, User> */
    function ltrOrg(): array
    {
        test()->seed(RolesAndPermissionsSeeder::class);
        test()->seed(HrContentSeeder::class);

        $d = Department::factory()->create(['name_ar' => 'قسم المبيعات', 'name_en' => 'Sales']);
        $other = Department::factory()->create();
        $office = Department::factory()->create();

        $u = [
            'M' => ltrUser($d),
            'E' => ltrUser($d),
            'Q' => ltrUser($d),
            'OM' => ltrUser($other),
            'H' => ltrUser($office, Role::Hr),
            'A' => ltrUser($office, Role::DeputyCeo), // the Deputy CEO: decides warnings (V3)
            'C' => ltrUser($office, Role::Ceo),
        ];

        $d->update(['manager_employee_id' => $u['M']->employee_id]);
        $other->update(['manager_employee_id' => $u['OM']->employee_id]);

        return $u;
    }

    function ltrUser(Department $department, Role ...$roles): User
    {
        $employee = Employee::factory()->inDepartment($department)->create(['full_name_ar' => fake('ar_SA')->name()]);
        $user = User::factory()->forEmployee($employee)->create();
        $user->assignRole([Role::Employee->value, ...array_map(fn (Role $r): string => $r->value, $roles)]);

        return $user;
    }

    function ltrAs(User $user): User
    {
        Sanctum::actingAs($user);

        return $user;
    }
}
