<?php

declare(strict_types=1);

/*
 * LoadsSummaries loads its summary relations once per list (in newCollection(), which Laravel's collection() calls):
 * a list of 30 rows costs the same number of queries as a list of 3 (no N+1).
 */

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Models\Employee;
use Modules\Employees\Models\EmployeeJobHistory;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;

require_once dirname(__DIR__).'/Employees/Support/helpers.php';

it('loads the summary relations of a list once: job history with 3 and 30 rows costs the same queries', function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $hr = userWithRoles([Role::Hr]);
    $employee = Employee::factory()->create();

    $add = function (int $rows) use ($employee): void {
        foreach (range(1, $rows) as $_) {
            EmployeeJobHistory::factory()->create([
                'employee_id' => $employee->id,
                'changed_by_user_id' => userWithRoles([Role::Hr])->id, // a different summary user per row
            ]);
        }
    };
    $count = function () use ($hr, $employee): int {
        app('auth')->forgetGuards();
        Sanctum::actingAs(User::query()->findOrFail($hr->id));
        DB::flushQueryLog();
        DB::enableQueryLog();
        $rows = $this->getJson("/api/v1/employees/{$employee->id}/job-history?per_page=100")->assertOk()->json('data');
        $n = count(DB::getQueryLog());
        DB::disableQueryLog();
        expect($rows)->not->toBeEmpty();

        return $n;
    };

    $add(3);
    $small = $count();
    $add(27);
    $large = $count();

    expect($large - $small)->toBeLessThanOrEqual(2, "{$small} queries for 3 rows, {$large} for 30 (N+1)");
});
