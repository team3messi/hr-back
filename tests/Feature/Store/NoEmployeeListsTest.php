<?php

declare(strict_types=1);

use Database\Seeders\LeaveSetupSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;

require_once __DIR__.'/../Employees/Support/helpers.php';

/*
| Phase 9: list endpoints must not fail (500) for an account without an employee record (e.g. the system admin).
*/

beforeEach(function () {
    $this->seed([RolesAndPermissionsSeeder::class, LeaveSetupSeeder::class]);
});

it('lists handovers and leave requests for an account without an employee (empty, never a 500)', function () {
    // V20b: only the system admin may exist without an employee record.
    Sanctum::actingAs(tap(User::factory()->create())->assignRole(Role::SystemAdmin->value));

    $this->getJson('/api/v1/handovers')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/leave-requests')->assertOk()->assertJsonCount(0, 'data');
});

/*
| Sweep (owner, 2026-11-22): every parameter-free GET route under /api/v1 answers without a server error for every
| account type, including the system admin without an employee record. Found by the role probe: GET item-requests
| answered 500 for such an account.
*/
it('never answers a 5xx on any parameter-free GET route, for any account type', function () {
    $department = Department::factory()->create();
    $employeeUser = fn (array $roles) => tap(User::factory()->forEmployee(
        Employee::factory()->inDepartment($department)->create()
    )->create())->assignRole(['employee', ...$roles]);

    $manager = $employeeUser([]);
    $department->update(['manager_employee_id' => $manager->employee_id]);

    $accounts = [
        'employee' => $employeeUser([]),
        'department_head' => $manager,
        'hr' => $employeeUser([Role::Hr->value]),
        'ceo' => $employeeUser([Role::Ceo->value]),
        'deputy_ceo' => $employeeUser([Role::DeputyCeo->value]),
        'storekeeper' => $employeeUser([Role::Storekeeper->value]),
        'system_admin (no employee)' => tap(User::factory()->create())->assignRole(Role::SystemAdmin->value),
    ];

    $routes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($r) => in_array('GET', $r->methods(), true) && str_starts_with($r->uri(), 'api/v1/') && ! str_contains($r->uri(), '{'))
        ->map(fn ($r) => $r->uri())->values();

    expect($routes->count())->toBeGreaterThan(50);

    $errors = [];
    foreach ($accounts as $label => $user) {
        foreach ($routes as $uri) {
            // A savepoint per call: a failing SQL statement would otherwise abort the test's transaction.
            DB::beginTransaction();
            try {
                app('auth')->forgetGuards();
                Sanctum::actingAs($user->fresh());
                $status = $this->getJson('/'.$uri)->getStatusCode();
                if ($status >= 500) {
                    $errors[] = "{$label}: GET {$uri} → {$status}";
                }
            } finally {
                DB::rollBack();
            }
        }
    }

    expect($errors)->toBe([]);
});
