<?php

declare(strict_types=1);

use Laravel\Sanctum\Sanctum;
use Modules\Attendance\Models\AttendanceDay;

require_once dirname(__DIR__).'/Leave/Support/helpers.php';

beforeEach(function () {
    lvSetup();
    $this->travelTo('2026-11-19 10:00:00');
    $this->t = lvTeam();
    $this->other = lvTeam();
    $this->late = lvEmployee(['department_id' => $this->t['department']->id]);
    $this->absent = lvEmployee(['department_id' => $this->t['department']->id]);
    AttendanceDay::factory()->create(['employee_id' => $this->t['employee']->id, 'date' => '2026-11-18', 'status' => 'present', 'late_minutes' => 0]);
    AttendanceDay::factory()->create(['employee_id' => $this->late->id, 'date' => '2026-11-18', 'status' => 'present', 'late_minutes' => 25]);
    AttendanceDay::factory()->create(['employee_id' => $this->absent->id, 'date' => '2026-11-18', 'status' => 'absent', 'late_minutes' => 0]);
    AttendanceDay::factory()->create(['employee_id' => $this->other['employee']->id, 'date' => '2026-11-18', 'status' => 'absent', 'late_minutes' => 0]);
});

function deptIds(string $query): array
{
    return collect((array) test()->getJson('/api/v1/attendance/department?'.$query)->assertOk()->json('data'))->pluck('employee.id')->sort()->values()->all();
}

it('narrows one day to a status, or to late', function () {
    Sanctum::actingAs($this->t['managerUser']);
    $d = $this->t['department']->id;

    expect(deptIds("department_id={$d}&date=2026-11-18&status=present"))->toBe(collect([$this->t['employee']->id, $this->late->id])->sort()->values()->all())
        ->and(deptIds("department_id={$d}&date=2026-11-18&status=absent"))->toBe([$this->absent->id])
        ->and(deptIds("department_id={$d}&date=2026-11-18&status=late"))->toBe([$this->late->id]);
});

it('narrows the range form to the matching days', function () {
    Sanctum::actingAs($this->t['managerUser']);
    $r = $this->getJson("/api/v1/attendance/department?department_id={$this->t['department']->id}&from=2026-11-17&to=2026-11-18&status=late")->assertOk();

    expect(collect($r->json('data'))->pluck('employee.id')->all())->toBe([$this->late->id])
        ->and($r->json('data.0.days.0.late_minutes'))->toBe(25);
});

it('never widens the scope and refuses an unknown status', function () {
    Sanctum::actingAs($this->t['managerUser']);
    $d = $this->t['department']->id;

    expect(deptIds("department_id={$d}&date=2026-11-18&status=absent"))->not->toContain($this->other['employee']->id);
    $this->getJson("/api/v1/attendance/department?department_id={$d}&date=2026-11-18&status=asleep")->assertUnprocessable();
});
