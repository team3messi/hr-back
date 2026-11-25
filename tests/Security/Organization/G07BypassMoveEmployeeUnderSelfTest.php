<?php

declare(strict_types=1);

/*
 * BYPASS PROBE (re-verification of G-07 / H-03: "nobody makes themselves a manager"). Target area:
 * tests/Security/Organization/ (helpers path is the same from any tests/Security/<Area>/).
 * Fix reviewed: DepartmentRules.php:72-97 (assertNotSelfAppointed / assertNoSelfReach), called from
 * CreateDepartment.php:29 and UpdateDepartment.php:30,35. It blocks setting oneself as manager and moving a
 * DEPARTMENT under one's reach, but not moving an EMPLOYEE into one's reach: an HR member who legitimately heads
 * department A (appointed by someone else) PATCH /employees/{victim} {department_id: A}
 * (UpdateEmployee.php, no self-reach check) and becomes the victim's manager (Employee::isManagerOf, Employee.php:141):
 * first-stage approvals, evaluations, complaint routing, subtree profile access.
 * Safe (if the project extends H-03 to this path): 403/422 and the victim stays in their department.
 */

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Organization\Models\Department;

require_once dirname(__DIR__, 2).'/Feature/Leave/Support/helpers.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    lvSetup();
    $this->travelTo('2026-11-19 10:00:00');
    $this->team = lvTeam();
});

it('G-07 bypass: HR cannot gain manager reach over an employee by moving them into the department HR heads', function () {
    $hr = $this->team['hr'];
    $own = Department::factory()->create();
    makeDepartmentManager($hr->employee()->firstOrFail(), $own); // appointed earlier by another holder (allowed)
    $victim = $this->team['employee'];
    $original = $victim->department_id;

    Sanctum::actingAs($hr);
    $status = $this->patchJson("/api/v1/employees/{$victim->id}", ['department_id' => $own->id])->status();

    expect($status)->toBeIn([403, 422])
        ->and($victim->fresh()->department_id)->toBe($original)
        ->and($hr->employee()->firstOrFail()->isManagerOf($victim->fresh()))->toBeFalse();
});
