<?php

declare(strict_types=1);

use Database\Seeders\HrContentSeeder;
use Database\Seeders\LeaveSetupSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Modules\DepartmentReports\Providers\DepartmentReportsServiceProvider;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;
use Modules\Performance\Actions\ExcludeEvaluation;
use Modules\Performance\Models\EmployeeEvaluation;

require_once __DIR__.'/../Employees/Support/helpers.php';

/*
| Helpers for the DepartmentReports tests. Prefixed `dr`.
*/

if (! function_exists('drSetup')) {
    /** @return array{department: Department, manager: Employee, managerUser: User, employee: Employee, user: User, admin: User, hr: User} */
    function drSetup(): array
    {
        if (! app()->providerIsLoaded(DepartmentReportsServiceProvider::class)) {
            app()->register(DepartmentReportsServiceProvider::class);
            app('router')->getRoutes()->refreshNameLookups();
        }

        test()->seed([RolesAndPermissionsSeeder::class, LeaveSetupSeeder::class, HrContentSeeder::class]);
        $department = Department::factory()->create();
        $manager = Employee::factory()->inDepartment($department)->create(['hire_date' => '2020-01-01']);
        makeDepartmentManager($manager, $department);
        $employee = Employee::factory()->inDepartment($department)->create(['hire_date' => '2020-01-01']);

        return [
            'department' => $department,
            'manager' => $manager,
            'managerUser' => userWithRoles(employee: $manager),
            'employee' => $employee,
            'user' => userWithRoles(employee: $employee),
            'admin' => userWithRoles([Role::Hr]),
            'hr' => userWithRoles([Role::Hr]),
        ];
    }

    /** The manager excludes every form they evaluate (counts as done; no grades needed). */
    function drFinishEvaluations(Employee $manager, User $managerUser): void
    {
        foreach (EmployeeEvaluation::query()->where('evaluator_employee_id', $manager->id)->get() as $evaluation) {
            DB::transaction(fn () => app(ExcludeEvaluation::class)->handle($evaluation, $managerUser, 'On leave all month'));
        }
    }
}
