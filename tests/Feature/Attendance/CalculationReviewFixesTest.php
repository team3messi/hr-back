<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Modules\Attendance\Actions\RecalculateAttendance;
use Modules\Attendance\Enums\DayStatus;
use Modules\Attendance\Events\PunchesRecorded;
use Modules\Attendance\Models\AttendanceDay;
use Modules\Attendance\Services\Calculation\RecalculateAttendanceJob;
use Modules\Calendar\Models\ScheduleAssignment;
use Modules\Calendar\Models\WorkSchedule;
use Modules\Employees\Models\Employee;
use Modules\Organization\Models\Department;

require_once __DIR__.'/CalculationHelpers.php';

beforeEach(function () {
    lvSetup();
    $this->travelTo('2026-11-19 10:00:00');
    $this->employee = lvEmployee();
});

function atcRow(Employee $employee, string $date): ?AttendanceDay
{
    return AttendanceDay::query()->where('employee_id', $employee->id)->whereDate('date', $date)->first();
}

it('counts whole minutes: seconds never make anyone late, early or in overtime (owner decision)', function (string $in, string $out, int $late, int $early, int $overtime) {
    atcPunch($this->employee, "2026-11-15 {$in}");
    atcPunch($this->employee, "2026-11-15 {$out}");

    expect(atcDay($this->employee, '2026-11-15'))
        ->late_minutes->toBe($late)
        ->early_leave_minutes->toBe($early)
        ->overtime_minutes->toBe($overtime);
})->with([
    '08:10:59 is 10 minutes: within the grace' => ['08:10:59', '16:00:00', 0, 0, 0],
    '08:11:00 is late' => ['08:11:00', '16:00:00', 11, 0, 0],
    'left 10 min 59 s early: within the grace' => ['08:00:00', '15:49:01', 0, 0, 0],
    '16:15:59 is 15 minutes: no overtime' => ['08:00:00', '16:15:59', 0, 0, 0],
    '16:16:00 is overtime' => ['08:00:00', '16:16:00', 0, 0, 16],
]);

it('merges identical waiting jobs but never drops one queued while another runs (W4 #2)', function () {
    Queue::fake();

    RecalculateAttendanceJob::dispatch(null, '2026-11-01', '2026-11-18');
    RecalculateAttendanceJob::dispatch(null, '2026-11-01', '2026-11-18');
    Queue::assertPushed(RecalculateAttendanceJob::class, 1);

    // A worker releases the unique lock as soon as it STARTS the job (ShouldBeUniqueUntilProcessing)...
    (new UniqueLock(Cache::driver()))->release(new RecalculateAttendanceJob(null, '2026-11-01', '2026-11-18'));
    // ...so a change made while it runs queues a new recalculation.
    RecalculateAttendanceJob::dispatch(null, '2026-11-01', '2026-11-18');

    Queue::assertPushed(RecalculateAttendanceJob::class, 2);
    expect(new RecalculateAttendanceJob(null, 'a', 'b'))->toBeInstanceOf(ShouldBeUniqueUntilProcessing::class);
});

it('deletes today\'s row once today has no valid punch any more, e.g. after a void (W4 #4)', function () {
    $punch = atcPunch($this->employee, '2026-11-19 08:00');
    event(new PunchesRecorded($this->employee->id, ['2026-11-19']));
    expect(atcRow($this->employee, '2026-11-19')?->status)->toBe(DayStatus::Incomplete);

    $punch->update(['voided_at' => now(), 'void_reason' => 'Wrong person']);
    event(new PunchesRecorded($this->employee->id, ['2026-11-19']));

    expect(atcRow($this->employee, '2026-11-19'))->toBeNull();
});

describe('employee and department changes (W4 #3)', function () {
    it('follows a corrected hire date and a termination, from the earliest affected date', function () {
        app(RecalculateAttendance::class)->handle([$this->employee->id], CarbonImmutable::parse('2026-11-01'), CarbonImmutable::parse('2026-11-18'));
        expect(atcRow($this->employee, '2026-11-02'))->not->toBeNull();

        $this->employee->update(['hire_date' => '2026-11-10']);
        expect(atcRow($this->employee, '2026-11-02'))->toBeNull()
            ->and(atcRow($this->employee, '2026-11-10')?->status)->toBe(DayStatus::Absent);

        $this->employee->update(['hire_date' => '2026-11-01']);
        expect(atcRow($this->employee, '2026-11-02')?->status)->toBe(DayStatus::Absent);

        $this->employee->update(['status' => 'terminated', 'terminated_at' => '2026-11-15', 'termination_reason' => 'x']);
        expect(atcRow($this->employee, '2026-11-16'))->toBeNull()
            ->and(atcRow($this->employee, '2026-11-15'))->not->toBeNull();
    });

    it('recalculates after a move to a department with its own schedule, and after a department moves in the tree', function () {
        $late = WorkSchedule::factory()->withHours('10:00', '18:00')->create();
        $parent = Department::factory()->create();
        ScheduleAssignment::factory()->forDepartment($parent)->create(['work_schedule_id' => $late->id, 'effective_from' => '2000-01-01']);
        $child = Department::factory()->create();
        $staff = lvEmployee(['department_id' => $child->id]);
        app(RecalculateAttendance::class)->handle(null, CarbonImmutable::parse('2026-11-15'), CarbonImmutable::parse('2026-11-15'));
        expect(atcRow($this->employee, '2026-11-15')?->scheduled_start?->format('H:i'))->toBe('08:00')
            ->and(atcRow($staff, '2026-11-15')?->scheduled_start?->format('H:i'))->toBe('08:00');

        $this->employee->update(['department_id' => $parent->id]);
        $child->update(['parent_id' => $parent->id]);

        expect(atcRow($this->employee, '2026-11-15')?->scheduled_start?->format('H:i'))->toBe('10:00')
            ->and(atcRow($staff, '2026-11-15')?->scheduled_start?->format('H:i'))->toBe('10:00');
    });

    it('recalculates a restored employee', function () {
        $this->employee->delete();
        $this->employee->restore();

        expect(AttendanceDay::query()->where('employee_id', $this->employee->id)->count())->toBeGreaterThan(0);
    });
});

it('recalculates 1 employee × 30 days with few queries (memoized run, W4 #8)', function () {
    foreach (range(1, 18) as $day) {
        atcPunch($this->employee, sprintf('2026-11-%02d 08:05', $day));
        atcPunch($this->employee, sprintf('2026-11-%02d 16:00', $day));
    }

    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });

    $rows = app(RecalculateAttendance::class)->forEmployee($this->employee, CarbonImmutable::parse('2026-10-20'), CarbonImmutable::parse('2026-11-18'));

    expect($rows)->toHaveCount(30)
        ->and($queries)->toBeLessThanOrEqual(75); // 901 before the memoization; schedules now resolved for the whole range at once
});
