<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Modules\Attendance\Actions\RecalculateAttendance;
use Modules\Attendance\Contracts\MonthlyTotals;
use Modules\Attendance\Enums\DayStatus;
use Modules\Attendance\Enums\PunchSource;
use Modules\Attendance\Events\DayIncomplete;
use Modules\Attendance\Events\EmployeeAbsent;
use Modules\Attendance\Events\LatenessThresholdExceeded;
use Modules\Attendance\Models\AttendanceDay;
use Modules\Attendance\Models\AttendanceLatenessWarning;
use Modules\Attendance\Services\Calculation\RecalculateAttendanceJob;
use Modules\Attendance\Services\PunchRecorder;
use Modules\Calendar\Models\Holiday;
use Modules\Calendar\Models\ScheduleAssignment;
use Modules\Calendar\Models\WorkSchedule;
use Modules\Employees\Models\Employee;
use Modules\Leave\Actions\ShortenLeaveRequest;
use Modules\Leave\Models\LeaveRequest;
use Modules\Organization\Models\Department;
use Modules\Shared\Services\Settings;

require_once __DIR__.'/CalculationHelpers.php';

beforeEach(function () {
    lvSetup();
    $this->travelTo('2026-11-19 10:00:00');
    $this->employee = lvEmployee(['fingerprint_id' => '7001']);
});

function atcStatus(Employee $employee, string $date): ?DayStatus
{
    return AttendanceDay::query()->where('employee_id', $employee->id)->whereDate('date', $date)->first()?->status;
}

describe('recalculation triggers (T9)', function () {
    it('recalculates the punch dates (and the night-shift day before) when punches are recorded', function () {
        app(PunchRecorder::class)->recordFromMachine([
            ['fingerprint_id' => '7001', 'punched_at' => CarbonImmutable::parse('2026-11-16 08:00')],
            ['fingerprint_id' => '7001', 'punched_at' => CarbonImmutable::parse('2026-11-16 16:30')],
        ], PunchSource::Device);

        expect(atcStatus($this->employee, '2026-11-16'))->toBe(DayStatus::Present)
            ->and(atcStatus($this->employee, '2026-11-15'))->toBe(DayStatus::Absent)
            ->and(AttendanceDay::query()->where('employee_id', $this->employee->id)->whereDate('date', '2026-11-16')->sole()->overtime_minutes)->toBe(30);
    });

    it('queues the recalculation when one event brings more than 7 dates (device history push, import)', function () {
        Queue::fake();
        $punches = [];

        foreach (range(1, 8) as $day) {
            $punches[] = ['fingerprint_id' => '7001', 'punched_at' => CarbonImmutable::parse(sprintf('2026-11-%02d 08:00', $day))];
        }

        app(PunchRecorder::class)->recordFromMachine($punches, PunchSource::Import);

        Queue::assertPushed(RecalculateAttendanceJob::class, fn (RecalculateAttendanceJob $job): bool => $job->employeeIds === [$this->employee->id]
            && $job->from === '2026-10-31' && $job->to === '2026-11-08');
        expect(AttendanceDay::query()->count())->toBe(0);
    });

    it('computes 7 dates or fewer inline, without the queue', function () {
        Queue::fake();
        $punches = [];

        foreach (range(1, 7) as $day) {
            $punches[] = ['fingerprint_id' => '7001', 'punched_at' => CarbonImmutable::parse(sprintf('2026-11-%02d 08:00', $day))];
        }

        // An import (HR's file): old device pushes would be quarantined (G-04) and never computed.
        app(PunchRecorder::class)->recordFromMachine($punches, PunchSource::Import);

        Queue::assertNotPushed(RecalculateAttendanceJob::class);
        expect(AttendanceDay::query()->where('employee_id', $this->employee->id)->count())->toBe(8); // 31 Oct – 7 Nov
    });

    it('computes the queued range when the job runs', function () {
        $punches = [];

        foreach (range(1, 8) as $day) {
            $punches[] = ['fingerprint_id' => '7001', 'punched_at' => CarbonImmutable::parse(sprintf('2026-11-%02d 08:00', $day))];
        }

        app(PunchRecorder::class)->recordFromMachine($punches, PunchSource::Import); // sync queue in tests

        expect(AttendanceDay::query()->where('employee_id', $this->employee->id)->count())->toBe(9)
            ->and(atcStatus($this->employee, '2026-11-08'))->toBe(DayStatus::Incomplete);
    });

    it('computes today only once punches exist, never the future', function () {
        $action = app(RecalculateAttendance::class);

        $action->handle([$this->employee->id], CarbonImmutable::parse('2026-11-19'), CarbonImmutable::parse('2026-11-21'));
        expect(AttendanceDay::query()->count())->toBe(0);

        atcPunch($this->employee, '2026-11-19 08:00');
        $action->handle([$this->employee->id], CarbonImmutable::parse('2026-11-19'), CarbonImmutable::parse('2026-11-21'));
        expect(atcStatus($this->employee, '2026-11-19'))->toBe(DayStatus::Incomplete)
            ->and(AttendanceDay::query()->count())->toBe(1);
    });

    it('follows leave decided through the engine, recorded, cancelled and shortened', function () {
        $team = lvTeam(['fingerprint_id' => '7002']);
        $employee = $team['employee'];
        atcDay($employee, '2026-11-15');
        atcDay($employee, '2026-11-16');
        expect(atcStatus($employee, '2026-11-15'))->toBe(DayStatus::Absent);

        // HR records past leave (approved at once): the days become on_leave.
        Sanctum::actingAs($team['hr']);
        $id = $this->postJson('/api/v1/leave-requests', [
            'leave_type_id' => lvType('annual')->id, 'employee_id' => $employee->id, 'starts_on' => '2026-11-15', 'ends_on' => '2026-11-16',
        ])->assertCreated()->json('data.id');
        expect(atcStatus($employee, '2026-11-15'))->toBe(DayStatus::OnLeave)
            ->and(atcStatus($employee, '2026-11-16'))->toBe(DayStatus::OnLeave);

        // H-21: shortening into days already past is refused (a second person's decision): the days stay on leave.
        expect(fn () => app(ShortenLeaveRequest::class)->handle(LeaveRequest::query()->findOrFail($id), CarbonImmutable::parse('2026-11-15'), $team['hr']))
            ->toThrow(ValidationException::class);
        expect(atcStatus($employee, '2026-11-16'))->toBe(DayStatus::OnLeave);

        // Sick leave approved through the engine (manager → HR).
        Sanctum::actingAs($team['user']);
        $sick = LeaveRequest::query()->findOrFail($this->postJson('/api/v1/leave-requests', [
            'leave_type_id' => lvType('sick')->id, 'starts_on' => '2026-11-17',
        ])->assertCreated()->json('data.id'));
        atcDay($employee, '2026-11-17');
        lvApprove($sick, $team['managerUser']);
        expect(atcStatus($employee, '2026-11-17'))->toBe(DayStatus::Absent);
        lvApprove($sick, $team['hr']);
        expect(atcStatus($employee, '2026-11-17'))->toBe(DayStatus::OnLeave);
    });

    it('recalculates when a holiday is added and when the weekend changes', function () {
        atcDay($this->employee, '2026-11-15');
        atcDay($this->employee, '2026-11-14');

        Holiday::factory()->create(['starts_on' => '2026-11-15', 'ends_on' => '2026-11-15', 'repeats_yearly' => false]);
        expect(atcStatus($this->employee, '2026-11-15'))->toBe(DayStatus::Holiday);

        app(Settings::class)->set('weekend_days', [5, 6]);
        expect(atcStatus($this->employee, '2026-11-14'))->toBe(DayStatus::Weekend);
    });

    it('recalculates the employees of a changed assignment', function () {
        $department = Department::factory()->create();
        $staff = lvEmployee(['department_id' => $department->id]);
        $other = lvEmployee();
        atcPunch($staff, '2026-11-15 09:00');
        atcPunch($staff, '2026-11-15 15:00');
        atcDay($staff, '2026-11-15');
        atcDay($other, '2026-11-15');
        $before = AttendanceDay::query()->where('employee_id', $other->id)->sole()->computed_at;
        $this->travel(1)->minutes();

        $late = WorkSchedule::factory()->withHours('09:00', '15:00')->create();
        ScheduleAssignment::factory()->forDepartment($department)->create(['work_schedule_id' => $late->id, 'effective_from' => '2026-11-01']);

        expect(AttendanceDay::query()->where('employee_id', $staff->id)->whereDate('date', '2026-11-15')->sole())
            ->late_minutes->toBe(0)->early_leave_minutes->toBe(0)
            ->and(AttendanceDay::query()->where('employee_id', $other->id)->sole()->computed_at->equalTo($before))->toBeTrue();
    });
});

describe('attendance:finalize-days (hourly)', function () {
    beforeEach(function () {
        // Hired the day before yesterday: the 3-day lookback only covers 17 and 18 November for these employees.
        $this->employee->update(['hire_date' => '2026-11-17']);
    });

    it('finalizes closed days and notifies unexcused absences and incomplete days once (T2, T4)', function () {
        Event::fake([EmployeeAbsent::class, DayIncomplete::class]);
        $incomplete = lvEmployee(hire: '2026-11-18');
        atcPunch($incomplete, '2026-11-18 08:00');
        $present = lvEmployee(hire: '2026-11-18');
        atcPunch($present, '2026-11-18 08:00');
        atcPunch($present, '2026-11-18 16:00');
        $onLeave = lvEmployee(hire: '2026-11-18');
        lvRequest($onLeave, lvType('annual'), ['2026-11-18']);

        $this->artisan('attendance:finalize-days')->assertSuccessful();
        $this->artisan('attendance:finalize-days')->assertSuccessful();

        Event::assertDispatchedTimes(EmployeeAbsent::class, 2); // 17 and 18 November
        Event::assertDispatched(EmployeeAbsent::class, fn (EmployeeAbsent $e): bool => $e->employeeId === $this->employee->id && $e->date === '2026-11-18');
        Event::assertDispatchedTimes(DayIncomplete::class, 1);
        Event::assertDispatched(DayIncomplete::class, fn (DayIncomplete $e): bool => $e->employeeId === $incomplete->id && $e->date === '2026-11-18');
        expect(atcStatus($present, '2026-11-18'))->toBe(DayStatus::Present)
            ->and(atcStatus($onLeave, '2026-11-18'))->toBe(DayStatus::OnLeave)
            ->and(AttendanceDay::query()->where('employee_id', $this->employee->id)->whereNotNull('absence_notified_at')->count())->toBe(2);
    });

    it('keeps the notified marks when a day is recomputed later, and still answers to the old command name', function () {
        Event::fake([EmployeeAbsent::class]);
        $this->artisan('attendance:finalize-days')->assertSuccessful();
        $this->artisan('attendance:recalculate --from=2026-11-17 --to=2026-11-18')->assertSuccessful();
        $this->artisan('attendance:compute-previous-day')->assertSuccessful();

        Event::assertDispatchedTimes(EmployeeAbsent::class, 2);
    });

    it('does not finalize a night shift before its window closes: no false incomplete overnight (W4 #1)', function () {
        Event::fake([DayIncomplete::class, EmployeeAbsent::class]);
        $night = lvEmployee(hire: '2026-11-18');
        atcSchedule($night, '22:00', '06:00', crossesMidnight: true);
        atcPunch($night, '2026-11-18 22:00');

        $this->travelTo('2026-11-19 00:50:00'); // still at work: the 18th's window closes at 12:00
        $this->artisan('attendance:recalculate --from=2026-11-18')->assertSuccessful(); // a transient row may exist
        $this->artisan('attendance:finalize-days')->assertSuccessful();
        expect(AttendanceDay::query()->where('employee_id', $night->id)->whereDate('date', '2026-11-18')->sole()->incomplete_notified_at)->toBeNull();
        Event::assertNotDispatched(DayIncomplete::class);

        atcPunch($night, '2026-11-19 06:00');
        $this->travelTo('2026-11-19 12:50:00'); // window closed at 12:00
        $this->artisan('attendance:finalize-days')->assertSuccessful();

        expect(atcStatus($night, '2026-11-18'))->toBe(DayStatus::Present);
        Event::assertNotDispatched(DayIncomplete::class, fn (DayIncomplete $e): bool => $e->employeeId === $night->id);
    });

    it('catches up missed runs within the 3-day lookback (W4 #9)', function () {
        Event::fake([EmployeeAbsent::class]);
        $this->travelTo('2026-11-21 10:00:00'); // nothing ran on 19, 20 November

        $this->artisan('attendance:finalize-days')->assertSuccessful();

        Event::assertDispatched(EmployeeAbsent::class, fn (EmployeeAbsent $e): bool => $e->employeeId === $this->employee->id && $e->date === '2026-11-18');
        Event::assertDispatched(EmployeeAbsent::class, fn (EmployeeAbsent $e): bool => $e->date === '2026-11-19');
        Event::assertNotDispatched(EmployeeAbsent::class, fn (EmployeeAbsent $e): bool => $e->date === '2026-11-20'); // Friday: weekend
    });
});

it('recalculates a range for one employee from the command (by employee number)', function () {
    $other = lvEmployee();
    $this->artisan("attendance:recalculate --from=2026-11-14 --to=2026-11-16 --employee={$this->employee->employee_number}")->assertSuccessful();

    expect(AttendanceDay::query()->where('employee_id', $this->employee->id)->count())->toBe(3)
        ->and(AttendanceDay::query()->where('employee_id', $other->id)->count())->toBe(0);

    $this->artisan('attendance:recalculate --employee=nobody')->assertFailed();
    $this->artisan('attendance:recalculate --from=2026-11-16 --to=2026-11-14')->assertFailed();
});

describe('lateness warning (T3)', function () {
    it('warns once when the month\'s late + early minutes first exceed the threshold', function () {
        Event::fake([LatenessThresholdExceeded::class]);
        foreach (['2026-11-15' => '08:31', '2026-11-16' => '08:30'] as $date => $in) {
            atcPunch($this->employee, "{$date} {$in}");
            atcPunch($this->employee, "{$date} 16:00");
        }

        $this->artisan('attendance:recalculate --from=2026-11-15 --to=2026-11-15')->assertSuccessful();
        Event::assertNotDispatched(LatenessThresholdExceeded::class); // 31 minutes

        $this->artisan('attendance:recalculate --from=2026-11-15 --to=2026-11-16')->assertSuccessful(); // 61 > 60
        $this->artisan('attendance:recalculate --from=2026-11-15 --to=2026-11-16')->assertSuccessful();

        Event::assertDispatchedTimes(LatenessThresholdExceeded::class, 1);
        Event::assertDispatched(LatenessThresholdExceeded::class, fn (LatenessThresholdExceeded $e): bool => $e->minutes === 61 && $e->year === 2026 && $e->month === 11);
        expect(AttendanceLatenessWarning::query()->sole()->minutes_at_warning)->toBe(61);
    });

    it('does not warn at exactly the threshold', function () {
        Event::fake([LatenessThresholdExceeded::class]);
        foreach (['2026-11-15' => '08:30', '2026-11-16' => '08:30'] as $date => $in) {
            atcPunch($this->employee, "{$date} {$in}");
            atcPunch($this->employee, "{$date} 16:00");
        }

        $this->artisan('attendance:recalculate --from=2026-11-15 --to=2026-11-16')->assertSuccessful();

        Event::assertNotDispatched(LatenessThresholdExceeded::class);
    });
});

describe('monthly totals', function () {
    it('totals one employee\'s month', function () {
        atcPunch($this->employee, '2026-11-15 08:20');
        atcPunch($this->employee, '2026-11-15 17:00');
        atcPunch($this->employee, '2026-11-16 08:00');
        lvRequest($this->employee, lvType('annual'), ['2026-11-17']);
        $this->artisan('attendance:recalculate --from=2026-11-13 --to=2026-11-18')->assertSuccessful();

        $totals = app(MonthlyTotals::class)->forEmployee($this->employee, 2026, 11);

        expect($totals)
            ->presentDays->toBe(2)
            ->incompleteDays->toBe(1)
            ->unexcusedAbsentDays->toBe(2) // 14th and 18th
            ->onLeaveDays->toBe(1)
            ->workedMinutes->toBe(520)
            ->lateMinutes->toBe(20)
            ->overtimeMinutes->toBe(60)
            ->lateDays->toBe(1)
            ->and($totals->latenessMinutes())->toBe(20)
            ->and(app(MonthlyTotals::class)->forEmployee($this->employee, 2026, 10)->presentDays)->toBe(0);
    });

    it('totals a department subtree, including employees who left during the month', function () {
        $department = Department::factory()->create();
        $child = Department::factory()->create(['parent_id' => $department->id]);
        $a = lvEmployee(['department_id' => $department->id, 'employee_number' => 'A1']);
        $b = lvEmployee(['department_id' => $child->id, 'employee_number' => 'B1']);
        $left = lvEmployee(['department_id' => $department->id, 'employee_number' => 'C1', 'status' => 'terminated', 'terminated_at' => '2026-11-16', 'termination_reason' => 'x']);
        lvEmployee(['department_id' => $department->id, 'employee_number' => 'D1', 'status' => 'terminated', 'terminated_at' => '2026-09-01', 'termination_reason' => 'x']);
        lvEmployee(['employee_number' => 'Z1']);
        $this->artisan('attendance:recalculate --from=2026-11-15 --to=2026-11-15')->assertSuccessful();

        $rows = app(MonthlyTotals::class)->forDepartment($department, 2026, 11);

        expect(array_map(fn ($t) => $t->employeeId, $rows))->toBe([$a->id, $b->id, $left->id])
            ->and($rows[0]->unexcusedAbsentDays)->toBe(1);
    });
});
