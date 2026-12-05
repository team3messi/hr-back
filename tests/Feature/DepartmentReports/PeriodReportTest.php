<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Modules\Attendance\Enums\DayStatus;
use Modules\Attendance\Models\AttendanceDay;
use Modules\Leave\Models\LeaveRequest;
use Modules\Leave\Models\LeaveRequestDay;
use Modules\Leave\Models\LeaveType;

require_once __DIR__.'/../Requests/needs_helpers.php';
require_once __DIR__.'/../../Security/Exports/ExportsSupport.php';

/*
 * V57: a report of one employee or one team over any span of days, compiled from the data (nobody writes it), for
 * HR (any) and department managers (their subtree), exportable to Excel.
 */
beforeEach(function () {
    Storage::fake('local');
    $this->travelTo('2026-12-05 10:00:00');
    $this->w = needsWorld(); // gm > it (manager, employee, colleague); ops (hr)
    AttendanceDay::query()->delete();

    $day = fn ($user, string $date, DayStatus $status, array $extra = []) => AttendanceDay::factory()->create([
        'employee_id' => $user->employee_id, 'date' => $date, 'status' => $status, 'late_minutes' => 0,
        'early_leave_minutes' => 0, 'overtime_minutes' => 0, 'worked_minutes' => 480, ...$extra,
    ]);
    $day($this->w->employee, '2026-11-30', DayStatus::Present, ['late_minutes' => 10]);
    $day($this->w->employee, '2026-12-01', DayStatus::Present, ['late_minutes' => 5, 'overtime_minutes' => 30]);
    $day($this->w->employee, '2026-12-02', DayStatus::Absent, ['worked_minutes' => 0, 'is_excused' => false]);
    $day($this->w->employee, '2026-11-01', DayStatus::Present, ['late_minutes' => 99]); // outside the week
    $day($this->w->colleague, '2026-12-01', DayStatus::Present);

    $leave = LeaveRequest::factory()->approved()->create([
        'employee_id' => $this->w->colleague->employee_id,
        'leave_type_id' => LeaveType::query()->where('code', 'annual')->value('id'),
        'starts_on' => '2026-12-03', 'ends_on' => '2026-12-03',
    ]);
    LeaveRequestDay::factory()->create(['leave_request_id' => $leave->id, 'employee_id' => $this->w->colleague->employee_id, 'date' => '2026-12-03', 'amount' => 1]);

    $this->week = ['from' => '2026-11-29', 'to' => '2026-12-05'];
});

it('reports one employee for a week from the data', function () {
    actingAsUser($this->w->hr);

    $this->getJson('/api/v1/period-reports?'.http_build_query(['employee_id' => $this->w->employee->employee_id, ...$this->week]))
        ->assertOk()
        ->assertJsonPath('data.days', 7)
        ->assertJsonPath('data.subject.type', 'employee')
        ->assertJsonCount(1, 'data.employees')
        ->assertJsonPath('data.employees.0.present_days', 2)
        ->assertJsonPath('data.employees.0.unexcused_absent_days', 1)
        ->assertJsonPath('data.employees.0.late_days', 2)
        ->assertJsonPath('data.employees.0.late_minutes', 15)
        ->assertJsonPath('data.employees.0.overtime_minutes', 30)
        ->assertJsonPath('data.includes_warnings', true)
        ->assertJsonPath('data.employees.0.warnings', 0);
});

it('reports a team with its sub-departments and totals, without warnings for a manager', function () {
    actingAsUser($this->w->topManager); // manages gm, so also it

    $data = $this->getJson('/api/v1/period-reports?'.http_build_query(['department_id' => $this->w->gm->id, ...$this->week]))
        ->assertOk()
        ->assertJsonPath('data.subject.type', 'department')
        ->assertJsonPath('data.includes_warnings', false)
        ->json('data');

    $byId = collect($data['employees'])->keyBy('employee_id');
    expect($byId[$this->w->colleague->employee_id]['leave_days'])->toEqual(1)
        ->and($byId[$this->w->employee->employee_id]['late_minutes'])->toBe(15)
        ->and($data['totals']['present_days'])->toEqual(3)
        ->and($data['totals'])->not->toHaveKey('warnings')
        ->and($data['employees'][0])->not->toHaveKey('warnings');
});

it('keeps managers to their own teams and refuses others', function () {
    actingAsUser($this->w->manager); // manages it only
    $this->getJson('/api/v1/period-reports?'.http_build_query(['department_id' => $this->w->ops->id, ...$this->week]))
        ->assertUnprocessable()->assertJsonValidationErrors('department_id');
    $this->getJson('/api/v1/period-reports?'.http_build_query(['employee_id' => $this->w->hr->employee_id, ...$this->week]))
        ->assertUnprocessable()->assertJsonValidationErrors('employee_id');
    $this->getJson('/api/v1/period-reports?'.http_build_query(['department_id' => $this->w->it->id, ...$this->week]))->assertOk();

    actingAsUser($this->w->employee);
    $this->getJson('/api/v1/period-reports?'.http_build_query(['employee_id' => $this->w->employee->employee_id, ...$this->week]))->assertForbidden();
});

it('validates the period', function () {
    actingAsUser($this->w->hr);
    $base = ['department_id' => $this->w->it->id];

    $this->getJson('/api/v1/period-reports?'.http_build_query([...$base, 'from' => '2026-12-05', 'to' => '2026-12-01']))
        ->assertUnprocessable()->assertJsonValidationErrors('to');
    $this->getJson('/api/v1/period-reports?'.http_build_query([...$base, 'from' => '2025-01-01', 'to' => '2026-12-01']))
        ->assertUnprocessable()->assertJsonValidationErrors('to');
    $this->getJson('/api/v1/period-reports?'.http_build_query(['from' => '2026-12-01', 'to' => '2026-12-05']))
        ->assertUnprocessable()->assertJsonValidationErrors(['employee_id', 'department_id']);
});

it('exports the team report to Excel, one row per employee and a total row', function () {
    $id = expRun($this->w->hr, 'report_period', ['department_id' => $this->w->it->id, ...$this->week]);
    $text = expAllText(expDownload($this->w->hr, $id));

    expect($text)->toContain('Late minutes')->toContain('Leave days taken')->toContain('Total')
        ->toContain($this->w->employee->employee->full_name_ar);

    expect(expPost($this->w->employee, 'report_period', ['department_id' => $this->w->it->id, ...$this->week])->status())->toBe(403);
});

it('lists the teams the reader may pick', function () {
    actingAsUser($this->w->manager);
    $ids = collect($this->getJson('/api/v1/period-reports/teams')->assertOk()->json('data'))->pluck('id');
    expect($ids->all())->toBe([$this->w->it->id]);

    actingAsUser($this->w->hr);
    expect(collect($this->getJson('/api/v1/period-reports/teams')->assertOk()->json('data'))->pluck('id'))
        ->toContain($this->w->ops->id, $this->w->gm->id, $this->w->it->id);

    actingAsUser($this->w->employee);
    $this->getJson('/api/v1/period-reports/teams')->assertForbidden();
});
