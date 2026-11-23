<?php

declare(strict_types=1);

use Database\Seeders\LeaveSetupSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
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
/** @return array<string, User> one account per account type, incl. the system admin without an employee record */
function nelAccounts(): array
{
    $department = Department::factory()->create();
    $employeeUser = fn (array $roles) => tap(User::factory()->forEmployee(
        Employee::factory()->inDepartment($department)->create()
    )->create())->assignRole(['employee', ...$roles]);

    $manager = $employeeUser([]);
    $department->update(['manager_employee_id' => $manager->employee_id]);

    return [
        'employee' => $employeeUser([]),
        'department_head' => $manager,
        'hr' => $employeeUser([Role::Hr->value]),
        'ceo' => $employeeUser([Role::Ceo->value]),
        'deputy_ceo' => $employeeUser([Role::DeputyCeo->value]),
        'storekeeper' => $employeeUser([Role::Storekeeper->value]),
        'system_admin (no employee)' => tap(User::factory()->create())->assignRole(Role::SystemAdmin->value),
    ];
}

/** @return list<string> every parameter-free GET route under /api/v1 */
function nelRoutes(): array
{
    $routes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($r) => in_array('GET', $r->methods(), true) && str_starts_with($r->uri(), 'api/v1/') && ! str_contains($r->uri(), '{'))
        ->map(fn ($r) => $r->uri())->values()->all();

    expect(count($routes))->toBeGreaterThan(50);

    return $routes;
}

/**
 * Calls every route as every account, each call in a savepoint (a failing SQL statement would otherwise abort the
 * test's transaction), and returns the calls that $wrong flags.
 *
 * @param  callable(string): TestResponse  $call
 * @param  callable(TestResponse): ?string  $wrong
 * @return list<string>
 */
function nelSweep(callable $call, callable $wrong): array
{
    $errors = [];
    $routes = nelRoutes();

    foreach (nelAccounts() as $label => $user) {
        foreach ($routes as $uri) {
            DB::beginTransaction();
            try {
                app('auth')->forgetGuards();
                Sanctum::actingAs($user->fresh());
                $problem = $wrong($call('/'.$uri), $uri);
                if ($problem !== null) {
                    $errors[] = "{$label}: GET {$uri} → {$problem}";
                }
            } finally {
                DB::rollBack();
            }
        }
    }

    return $errors;
}

it('never answers a 5xx on any parameter-free GET route, for any account type', function () {
    $errors = nelSweep(
        fn (string $uri) => $this->getJson($uri),
        fn ($response): ?string => $response->getStatusCode() >= 500 ? (string) $response->getStatusCode() : null,
    );

    expect($errors)->toBe([]);
});

/*
| OBS-1 (owner, 2026-11-23): the same sweep WITHOUT an Accept header: every /api request answers JSON whatever the
| Accept header, so no account type ever gets a 5xx or a non-JSON body.
*/
it('never answers a 5xx or a non-JSON body without an Accept header, for any account type (OBS-1)', function () {
    // Parameter-free GET routes whose SUCCESS is a file download (errors from them must still be JSON).
    $fileDownloads = ['api/v1/store/imports/template'];

    $errors = nelSweep(
        fn (string $uri) => $this->call('GET', $uri, [], [], [], ['HTTP_ACCEPT' => null]),
        function ($response, string $uri = '') use ($fileDownloads): ?string {
            if ($response->getStatusCode() === 200 && in_array(ltrim($uri, '/'), $fileDownloads, true)) {
                return null;
            }
            $json = str_contains((string) $response->headers->get('Content-Type'), 'json') && is_array(json_decode((string) $response->getContent(), true));

            return $response->getStatusCode() >= 500 || ! $json ? $response->getStatusCode().($json ? '' : ' (not JSON)') : null;
        },
    );

    expect($errors)->toBe([]);
});
