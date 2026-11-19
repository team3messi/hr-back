<?php

declare(strict_types=1);

use Modules\Attendance\Enums\DayStatus;
use Modules\Attendance\Models\AttendanceDay;
use Modules\Calendar\Models\Holiday;
use Modules\Calendar\Models\ScheduleOverride;
use Modules\Calendar\Models\WorkSchedule;
use Modules\Leave\Enums\DayPart;
use Modules\Leave\Enums\LeaveRequestStatus;
use Modules\Shared\Services\Settings;

require_once __DIR__.'/CalculationHelpers.php';

// Today: Thursday 19 November 2026. Sunday 15 November is a normal working day (08:00–16:00); Friday 13 is the weekend.
beforeEach(function () {
    lvSetup();
    $this->travelTo('2026-11-19 10:00:00');
    $this->employee = lvEmployee();
});

it('computes a present day from the first and last valid punches', function () {
    atcPunch($this->employee, '2026-11-15 07:55');
    atcPunch($this->employee, '2026-11-15 12:00');
    atcPunch($this->employee, '2026-11-15 16:00');

    expect(atcDay($this->employee, '2026-11-15'))
        ->status->toBe(DayStatus::Present)
        ->first_in->format('H:i')->toBe('07:55')
        ->last_out->format('H:i')->toBe('16:00')
        ->worked_minutes->toBe(485)
        ->late_minutes->toBe(0)
        ->early_leave_minutes->toBe(0)
        ->overtime_minutes->toBe(0)
        ->scheduled_start->format('Y-m-d H:i')->toBe('2026-11-15 08:00')
        ->scheduled_end->format('H:i')->toBe('16:00')
        ->work_schedule_id->not->toBeNull()
        ->and(AttendanceDay::query()->count())->toBe(1);
});

it('counts lateness and early leave in full only beyond the 10-minute grace (A4)', function (string $in, string $out, int $late, int $early) {
    atcPunch($this->employee, "2026-11-15 {$in}");
    atcPunch($this->employee, "2026-11-15 {$out}");

    expect(atcDay($this->employee, '2026-11-15'))->late_minutes->toBe($late)->early_leave_minutes->toBe($early);
})->with([
    'exactly the grace' => ['08:10', '15:50', 0, 0],
    'one minute beyond' => ['08:11', '15:49', 11, 11],
    'well beyond' => ['09:30', '14:00', 90, 120],
]);

it('follows the grace setting', function () {
    app(Settings::class)->set('attendance_grace_minutes', 0);
    atcPunch($this->employee, '2026-11-15 08:05');
    atcPunch($this->employee, '2026-11-15 16:00');

    expect(atcDay($this->employee, '2026-11-15')->late_minutes)->toBe(5);
});

it('counts overtime after the shift end only above the 15-minute threshold, then in full (A6)', function (string $out, int $overtime) {
    atcPunch($this->employee, '2026-11-15 08:00');
    atcPunch($this->employee, "2026-11-15 {$out}");

    expect(atcDay($this->employee, '2026-11-15')->overtime_minutes)->toBe($overtime);
})->with([
    'at the threshold' => ['16:15', 0],
    'above it' => ['16:16', 16],
    'two hours' => ['18:00', 120],
]);

it('marks a working day without punches absent and unexcused (T2)', function () {
    expect(atcDay($this->employee, '2026-11-15'))
        ->status->toBe(DayStatus::Absent)
        ->is_excused->toBeFalse()
        ->first_in->toBeNull()
        ->worked_minutes->toBeNull();
});

it('marks a single punch incomplete: present, hours unknown (T4)', function () {
    atcPunch($this->employee, '2026-11-15 08:20');

    expect(atcDay($this->employee, '2026-11-15'))
        ->status->toBe(DayStatus::Incomplete)
        ->first_in->format('H:i')->toBe('08:20')
        ->last_out->toBeNull()
        ->worked_minutes->toBeNull()
        ->late_minutes->toBe(0);
});

it('ignores voided punches (T5)', function () {
    atcPunch($this->employee, '2026-11-15 08:00');
    atcPunch($this->employee, '2026-11-15 16:00', voided: true);

    expect(atcDay($this->employee, '2026-11-15')->status)->toBe(DayStatus::Incomplete);
});

it('records weekend and holiday work as overtime without a threshold, and marks the day weekend / holiday', function () {
    atcPunch($this->employee, '2026-11-13 09:00');
    atcPunch($this->employee, '2026-11-13 09:10');
    Holiday::factory()->create(['starts_on' => '2026-11-15', 'ends_on' => '2026-11-15', 'repeats_yearly' => false]);

    expect(atcDay($this->employee, '2026-11-13'))->status->toBe(DayStatus::Weekend)->overtime_minutes->toBe(10)->worked_minutes->toBe(10)
        ->and(atcDay($this->employee, '2026-11-15'))->status->toBe(DayStatus::Holiday)->overtime_minutes->toBe(0)
        ->and(atcDay($this->employee, '2026-11-14'))->status->toBe(DayStatus::Absent);
});

it('marks a scheduled day off not_scheduled (e.g. a part-time Thursday)', function () {
    atcSchedule($this->employee, '08:00', '16:00', weekdays: [0, 1, 2, 3]); // Sunday–Wednesday

    expect(atcDay($this->employee, '2026-11-12')->status)->toBe(DayStatus::NotScheduled)
        ->and(atcDay($this->employee, '2026-11-15')->status)->toBe(DayStatus::Absent);
});

describe('leave', function () {
    it('marks approved full-day leave on_leave; pending leave does not count', function () {
        lvRequest($this->employee, lvType('annual'), ['2026-11-15']);
        lvRequest($this->employee, lvType('annual'), ['2026-11-16'], LeaveRequestStatus::Pending);

        expect(atcDay($this->employee, '2026-11-15'))->status->toBe(DayStatus::OnLeave)->scheduled_start->format('H:i')->toBe('08:00')
            ->and(atcDay($this->employee, '2026-11-16')->status)->toBe(DayStatus::Absent);
    });

    it('expects only the other half on a half day of leave', function () {
        lvRequest($this->employee, lvType('annual'), ['2026-11-15'], part: DayPart::FirstHalf);
        lvRequest($this->employee, lvType('annual'), ['2026-11-16'], part: DayPart::SecondHalf);
        lvRequest($this->employee, lvType('annual'), ['2026-11-17'], part: DayPart::FirstHalf);
        atcPunch($this->employee, '2026-11-15 12:30');
        atcPunch($this->employee, '2026-11-15 16:00');
        atcPunch($this->employee, '2026-11-16 08:00');
        atcPunch($this->employee, '2026-11-16 12:00');

        expect(atcDay($this->employee, '2026-11-15'))
            ->status->toBe(DayStatus::Present)
            ->scheduled_start->format('H:i')->toBe('12:00')
            ->late_minutes->toBe(30)
            ->and(atcDay($this->employee, '2026-11-16'))
            ->scheduled_end->format('H:i')->toBe('12:00')
            ->early_leave_minutes->toBe(0)
            ->and(atcDay($this->employee, '2026-11-17')->status)->toBe(DayStatus::Absent);
    });

    it('treats both halves of the same date as a full day of leave', function () {
        lvRequest($this->employee, lvType('annual'), ['2026-11-15'], part: DayPart::FirstHalf);
        lvRequest($this->employee, lvType('annual'), ['2026-11-15'], part: DayPart::SecondHalf);

        expect(atcDay($this->employee, '2026-11-15')->status)->toBe(DayStatus::OnLeave);
    });

    it('lets approved hourly leave cover lateness and early leave (A4)', function () {
        lvRequest($this->employee, lvType('hourly'), ['2026-11-15'], part: DayPart::Hours, amountPerDay: 60, startsAt: '08:00:00', endsAt: '09:00:00');
        lvRequest($this->employee, lvType('hourly'), ['2026-11-16'], part: DayPart::Hours, amountPerDay: 60, startsAt: '08:00:00', endsAt: '09:00:00');
        lvRequest($this->employee, lvType('hourly'), ['2026-11-17'], part: DayPart::Hours, amountPerDay: 90, startsAt: '14:30:00', endsAt: '16:00:00');
        lvRequest($this->employee, lvType('hourly'), ['2026-11-18'], LeaveRequestStatus::Pending, DayPart::Hours, 60, '08:00:00', '09:00:00');

        foreach ([['2026-11-15', '09:05', '16:00'], ['2026-11-16', '09:30', '16:00'], ['2026-11-17', '08:00', '14:30'], ['2026-11-18', '09:05', '16:00']] as [$date, $in, $out]) {
            atcPunch($this->employee, "{$date} {$in}");
            atcPunch($this->employee, "{$date} {$out}");
        }

        expect(atcDay($this->employee, '2026-11-15'))->late_minutes->toBe(0)->covered_by_leave_minutes->toBe(60)
            ->and(atcDay($this->employee, '2026-11-16'))->late_minutes->toBe(30)->covered_by_leave_minutes->toBe(60)
            ->and(atcDay($this->employee, '2026-11-17'))->early_leave_minutes->toBe(0)->covered_by_leave_minutes->toBe(90)
            ->and(atcDay($this->employee, '2026-11-18'))->late_minutes->toBe(65)->covered_by_leave_minutes->toBe(0);
    });
});

describe('night shifts (A4)', function () {
    beforeEach(function () {
        atcSchedule($this->employee, '22:00', '06:00', crossesMidnight: true);
    });

    it('gives the start day the punches up to the next morning', function () {
        atcPunch($this->employee, '2026-11-15 21:55');
        atcPunch($this->employee, '2026-11-16 06:05');

        expect(atcDay($this->employee, '2026-11-15'))
            ->status->toBe(DayStatus::Present)
            ->worked_minutes->toBe(490)
            ->late_minutes->toBe(0)
            ->overtime_minutes->toBe(0)
            ->scheduled_end->format('Y-m-d H:i')->toBe('2026-11-16 06:00')
            ->and(atcDay($this->employee, '2026-11-16')->status)->toBe(DayStatus::Absent);
    });

    it('ends the night shift window 6 hours after the shift, never later than 1 hour before the next shift', function () {
        atcPunch($this->employee, '2026-11-15 22:20');
        atcPunch($this->employee, '2026-11-16 11:59'); // still the Sunday shift (window ends 12:00)
        atcPunch($this->employee, '2026-11-16 21:30'); // Monday's shift

        expect(atcDay($this->employee, '2026-11-15'))->late_minutes->toBe(20)->overtime_minutes->toBe(359)
            ->and(atcDay($this->employee, '2026-11-16'))->status->toBe(DayStatus::Incomplete);
    });

    it('records the hourly leave of a night shift after midnight', function () {
        lvRequest($this->employee, lvType('hourly'), ['2026-11-15'], part: DayPart::Hours, amountPerDay: 60, startsAt: '05:00:00', endsAt: '06:00:00');
        atcPunch($this->employee, '2026-11-15 22:00');
        atcPunch($this->employee, '2026-11-16 05:00');

        expect(atcDay($this->employee, '2026-11-15'))->early_leave_minutes->toBe(0)->covered_by_leave_minutes->toBe(60);
    });
});

it('uses the schedule version and the override (e.g. Ramadan) in effect on the date', function () {
    $ramadan = WorkSchedule::factory()->withHours('09:00', '14:00')->create();
    ScheduleOverride::factory()->create([
        'work_schedule_id' => $ramadan->id, 'starts_on' => '2026-11-15', 'ends_on' => '2026-11-16', 'applies_to_everyone' => true,
    ]);
    $own = atcSchedule($this->employee, '08:00', '16:00');
    $own->versions()->create(['effective_from' => '2026-11-17'])->days()->createMany(
        array_map(fn (int $d): array => ['weekday' => $d, 'starts_at' => '07:00', 'ends_at' => '15:00', 'crosses_midnight' => false], [6, 0, 1, 2, 3, 4]),
    );
    atcPunch($this->employee, '2026-11-15 09:20');
    atcPunch($this->employee, '2026-11-15 14:00');

    expect(atcDay($this->employee, '2026-11-15'))->scheduled_start->format('H:i')->toBe('09:00')->late_minutes->toBe(20)->work_schedule_id->toBe($ramadan->id)
        ->and(atcDay($this->employee, '2026-11-17')->scheduled_start?->format('H:i'))->toBe('07:00')
        ->and(atcDay($this->employee, '2026-11-14')->scheduled_start?->format('H:i'))->toBe('08:00');
});

it('keeps no row outside the employment (before hire, after termination)', function () {
    $newHire = lvEmployee(hire: '2026-11-16');
    $gone = lvEmployee(['status' => 'terminated', 'terminated_at' => '2026-11-14', 'termination_reason' => 'x']);
    AttendanceDay::factory()->create(['employee_id' => $gone->id, 'date' => '2026-11-15']);

    expect(atcDay($newHire, '2026-11-15'))->toBeNull()
        ->and(atcDay($newHire, '2026-11-16')?->status)->toBe(DayStatus::Absent)
        ->and(atcDay($gone, '2026-11-15'))->toBeNull()
        ->and(AttendanceDay::query()->where('employee_id', $gone->id)->exists())->toBeFalse();
});

it('is idempotent: recomputing keeps one row with the same values', function () {
    atcPunch($this->employee, '2026-11-15 08:30');
    atcPunch($this->employee, '2026-11-15 16:00');

    $first = atcDay($this->employee, '2026-11-15');
    $second = atcDay($this->employee, '2026-11-15');

    expect($second?->id)->toBe($first?->id)
        ->and($second?->late_minutes)->toBe(30)
        ->and(AttendanceDay::query()->count())->toBe(1);
});
