<?php

declare(strict_types=1);

/*
 * BYPASS PROBE (re-verification of F4). Target: tests/Security/Workflow/ (next to F2F4F5FeedAttendanceContractsTest).
 * Fix: Attendance/Http/Requests/DepartmentDayRequest.php:35-80 (prohibits / required_with / 93-day after-hook /
 * employeeId), Attendance/Actions/ShowAttendanceDepartmentDay.php:57 range() (subtree whereIn + whereKey).
 * Scenarios:
 *  1. PHASE_10_PLAN §5 matrix: "DH: its subtree (NEVER ITS OWN ROW in 'team' views, as today)". Both forms select every
 *     employee of the subtree, the head included (lvTeam's manager sits in the department), and `employee_id=<own id>`
 *     returns the head's own 93 days through the team view. SAFE (if the matrix applies to this endpoint): no row for
 *     the head. NOTE: the single-date form also includes the head today, so "as today" is ambiguous: lead to rule.
 *  2. `date` + `from`/`to` together → 422 (prohibits); `from` alone → 422; `employee_id[]=` array → 422 (never 500).
 *  3. A head passing a CHILD department of another head's tree it does not manage → 403 (no widening via department_id).
 */

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Attendance\Models\AttendanceDay;

require_once dirname(__DIR__, 2).'/Feature/Leave/Support/helpers.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    lvSetup();
    $this->travelTo('2026-11-19 10:00:00');
    $this->t = lvTeam();
    $this->other = lvTeam();
    AttendanceDay::factory()->create(['employee_id' => $this->t['manager']->id, 'date' => '2026-11-10']);
    AttendanceDay::factory()->create(['employee_id' => $this->t['employee']->id, 'date' => '2026-11-10']);
});

it('F4 guard (lead decision): the head\'s own row IS included in the range view, as in the single-date view', function () {
    $own = $this->t['department']->id;
    Sanctum::actingAs($this->t['managerUser']);

    $all = $this->getJson("/api/v1/attendance/department?department_id={$own}&from=2026-11-01&to=2026-11-30")->assertOk();
    expect(collect((array) $all->json('data'))->pluck('employee.id')->all())->toContain($this->t['manager']->id);
});

it('F4 bypass: mixed or partial forms are 422, never 500', function (string $query) {
    $own = $this->t['department']->id;
    Sanctum::actingAs($this->t['managerUser']);

    expect($this->getJson("/api/v1/attendance/department?department_id={$own}&{$query}")->status())->toBe(422);
})->with([
    'date with from/to' => ['date=2026-11-10&from=2026-11-01&to=2026-11-30'],
    'from alone' => ['from=2026-11-01'],
    'to before from' => ['from=2026-11-30&to=2026-11-01'],
    'employee_id array' => ['from=2026-11-01&to=2026-11-30&employee_id[]=x'],
    'impossible date' => ['from=2026-02-30&to=2026-03-01'],
]);

it('F4 bypass: a head cannot reach another tree through department_id', function () {
    Sanctum::actingAs($this->t['managerUser']);

    expect($this->getJson("/api/v1/attendance/department?department_id={$this->other['department']->id}&from=2026-11-01&to=2026-11-30&employee_id={$this->other['employee']->id}")->status())->toBe(403);
});
