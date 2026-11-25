<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Calendar\Enums\ScheduleSource;
use Modules\Calendar\Exceptions\NoWorkingDayFound;
use Modules\Calendar\Models\Holiday;
use Modules\Calendar\Models\ScheduleAssignment;
use Modules\Calendar\Models\ScheduleOverride;
use Modules\Calendar\Models\ScheduleOverrideTarget;
use Modules\Calendar\Models\WorkSchedule;
use Modules\Calendar\Services\ResolvedSchedule;
use Modules\Calendar\Services\WorkCalendar;
use Modules\Employees\Models\Employee;
use Modules\Organization\Models\Department;
use Modules\Shared\Services\Settings;

uses(RefreshDatabase::class);

// Reference week: Sun 2026-11-15 ... Thu 19, Fri 20 (default weekend), Sat 21.

function workCalendar(): WorkCalendar
{
    return app(WorkCalendar::class);
}

function calendarDate(string $date): CarbonImmutable
{
    return CarbonImmutable::parse($date);
}

function makeHoliday(string $from, ?string $to = null, bool $yearly = false, string $name = 'عطلة'): Holiday
{
    return Holiday::factory()->create([
        'name_ar' => $name,
        'starts_on' => $from,
        'ends_on' => $to ?? $from,
        'repeats_yearly' => $yearly,
    ]);
}

/** @param  array{departments?: list<Department>, employees?: list<Employee>}  $targets */
function makeScheduleOverride(WorkSchedule $schedule, string $from, string $to, array $targets = []): ScheduleOverride
{
    $override = ScheduleOverride::factory()->create([
        'work_schedule_id' => $schedule->id,
        'starts_on' => $from,
        'ends_on' => $to,
        'applies_to_everyone' => $targets === [],
    ]);

    foreach ($targets['departments'] ?? [] as $department) {
        ScheduleOverrideTarget::query()->create(['schedule_override_id' => $override->id, 'department_id' => $department->id]);
    }

    foreach ($targets['employees'] ?? [] as $employee) {
        ScheduleOverrideTarget::query()->create(['schedule_override_id' => $override->id, 'employee_id' => $employee->id]);
    }

    return $override;
}

describe('weekends', function () {
    it('uses Friday as the default weekend', function () {
        expect(workCalendar()->isWeekend(calendarDate('2026-11-20')))->toBeTrue()
            ->and(workCalendar()->isWeekend(calendarDate('2026-11-21')))->toBeFalse()
            ->and(workCalendar()->isWeekend(calendarDate('2026-11-19')))->toBeFalse();
    });

    it('reads weekend days from settings', function () {
        app(Settings::class)->set('weekend_days', [5, 6]);

        expect(workCalendar()->isWeekend(calendarDate('2026-11-21')))->toBeTrue()
            ->and(workCalendar()->isWorkingDay(calendarDate('2026-11-21')))->toBeFalse();
    });
});

describe('holidays', function () {
    it('matches a single-day holiday', function () {
        makeHoliday('2026-11-17');

        expect(workCalendar()->isHoliday(calendarDate('2026-11-17')))->toBeTrue()
            ->and(workCalendar()->isHoliday(calendarDate('2026-11-16')))->toBeFalse()
            ->and(workCalendar()->isHoliday(calendarDate('2027-11-17')))->toBeFalse();
    });

    it('matches every day of a range', function () {
        makeHoliday('2026-11-16', '2026-11-18');

        expect(workCalendar()->isHoliday(calendarDate('2026-11-15')))->toBeFalse()
            ->and(workCalendar()->isHoliday(calendarDate('2026-11-16')))->toBeTrue()
            ->and(workCalendar()->isHoliday(calendarDate('2026-11-17')))->toBeTrue()
            ->and(workCalendar()->isHoliday(calendarDate('2026-11-18')))->toBeTrue()
            ->and(workCalendar()->isHoliday(calendarDate('2026-11-19')))->toBeFalse();
    });

    it('repeats yearly holidays from their start year onward only', function () {
        makeHoliday('2026-03-21', '2026-03-22', yearly: true);

        expect(workCalendar()->isHoliday(calendarDate('2026-03-21')))->toBeTrue()
            ->and(workCalendar()->isHoliday(calendarDate('2030-03-22')))->toBeTrue()
            ->and(workCalendar()->isHoliday(calendarDate('2030-03-23')))->toBeFalse()
            ->and(workCalendar()->isHoliday(calendarDate('2025-03-21')))->toBeFalse();
    });

    it('repeats a range that wraps the year end', function () {
        makeHoliday('2026-12-31', '2027-01-01', yearly: true);

        expect(workCalendar()->isHoliday(calendarDate('2026-12-31')))->toBeTrue()
            ->and(workCalendar()->isHoliday(calendarDate('2027-01-01')))->toBeTrue()
            ->and(workCalendar()->isHoliday(calendarDate('2027-12-31')))->toBeTrue()
            ->and(workCalendar()->isHoliday(calendarDate('2028-01-01')))->toBeTrue()
            ->and(workCalendar()->isHoliday(calendarDate('2026-01-01')))->toBeFalse()
            ->and(workCalendar()->isHoliday(calendarDate('2027-01-02')))->toBeFalse();
    });

    it('repeats 29 February only in leap years', function () {
        makeHoliday('2028-02-29', yearly: true);

        expect(workCalendar()->isHoliday(calendarDate('2032-02-29')))->toBeTrue()
            ->and(workCalendar()->isHoliday(calendarDate('2029-02-28')))->toBeFalse()
            ->and(workCalendar()->isHoliday(calendarDate('2029-03-01')))->toBeFalse();
    });

    it('returns every holiday covering a date', function () {
        makeHoliday('2026-11-17', name: 'أ');
        makeHoliday('2026-11-16', '2026-11-18', name: 'ب');

        expect(workCalendar()->holidaysOn(calendarDate('2026-11-17'))->pluck('name_ar')->all())->toBe(['ب', 'أ']);
    });

    it('keeps a holiday on a weekend day as-is (no compensation day)', function () {
        makeHoliday('2026-11-20');

        expect(workCalendar()->isHoliday(calendarDate('2026-11-20')))->toBeTrue()
            ->and(workCalendar()->isWorkingDay(calendarDate('2026-11-19')))->toBeTrue()
            ->and(workCalendar()->isWorkingDay(calendarDate('2026-11-21')))->toBeTrue();
    });
});

describe('working days', function () {
    it('is a working day when neither weekend nor holiday', function () {
        makeHoliday('2026-11-17');

        expect(workCalendar()->isWorkingDay(calendarDate('2026-11-16')))->toBeTrue()
            ->and(workCalendar()->isWorkingDay(calendarDate('2026-11-17')))->toBeFalse()
            ->and(workCalendar()->isWorkingDay(calendarDate('2026-11-20')))->toBeFalse();
    });

    it('adds working days skipping weekends and holidays', function () {
        makeHoliday('2026-11-22');

        // Thu 19 + 1 → Sat 21 (Fri weekend); + 2 → Mon 23 (Sun 22 holiday).
        expect(workCalendar()->addWorkingDays(calendarDate('2026-11-19'), 1)->toDateString())->toBe('2026-11-21')
            ->and(workCalendar()->addWorkingDays(calendarDate('2026-11-19'), 2)->toDateString())->toBe('2026-11-23')
            ->and(workCalendar()->addWorkingDays(calendarDate('2026-11-19'), 0)->toDateString())->toBe('2026-11-19');
    });

    it('subtracts working days with a negative count', function () {
        makeHoliday('2026-11-19');

        // Sat 21 - 1 → Wed 18 (Fri weekend, Thu holiday).
        expect(workCalendar()->addWorkingDays(calendarDate('2026-11-21'), -1)->toDateString())->toBe('2026-11-18');
    });

    it('adds many working days across holiday windows', function () {
        // 60 working days from Sun 2026-11-15 with only Fridays off: 10 weeks of 6 days.
        expect(workCalendar()->addWorkingDays(calendarDate('2026-11-14'), 60)->toDateString())->toBe('2027-01-23');
    });

    it('counts working days in a range, both ends included', function () {
        makeHoliday('2026-11-17');

        expect(workCalendar()->workingDaysBetween(calendarDate('2026-11-15'), calendarDate('2026-11-21')))->toBe(5)
            ->and(workCalendar()->workingDaysBetween(calendarDate('2026-11-16'), calendarDate('2026-11-16')))->toBe(1)
            ->and(workCalendar()->workingDaysBetween(calendarDate('2026-11-21'), calendarDate('2026-11-15')))->toBe(0);
    });

    it('rejects adding working days when every day is a weekend day', function () {
        app(Settings::class)->set('weekend_days', [0, 1, 2, 3, 4, 5, 6]);

        workCalendar()->addWorkingDays(calendarDate('2026-11-19'), 1);
    })->throws(NoWorkingDayFound::class, 'Every weekday is a weekend day');

    it('stops with a domain error instead of looping when holidays cover every date (stored before the 31-day rule)', function () {
        // 29 Feb 2024 – 28 Feb 2025, yearly: from 2025 on, every date is covered.
        makeHoliday('2024-02-29', '2025-02-28', yearly: true);

        workCalendar()->addWorkingDays(calendarDate('2026-11-19'), 1);
    })->throws(NoWorkingDayFound::class, 'No working day found in 3660 consecutive days');

    it('goes back past such a holiday to the dates it does not cover', function () {
        makeHoliday('2024-02-29', '2025-02-28', yearly: true); // 1 Jan – 28 Feb 2024 stay uncovered

        expect(workCalendar()->addWorkingDays(calendarDate('2026-11-19'), -1)->toDateString())->toBe('2024-02-28');
    });

    it('still finds a working day after a long run of holidays', function () {
        makeHoliday('2026-11-22', '2028-11-21'); // two years of holidays, not repeating

        expect(workCalendar()->addWorkingDays(calendarDate('2026-11-21'), 1)->toDateString())->toBe('2028-11-22');
    });
});

describe('schedule resolution', function () {
    beforeEach(function () {
        $this->root = Department::factory()->create();
        $this->middle = Department::factory()->childOf($this->root)->create();
        $this->leaf = Department::factory()->childOf($this->middle)->create();
        $this->employee = Employee::factory()->inDepartment($this->leaf)->create();
        $this->company = WorkSchedule::factory()->withHours()->create();
        ScheduleAssignment::factory()->create(['work_schedule_id' => $this->company->id]);
    });

    it('falls back to the company assignment', function () {
        $resolved = workCalendar()->scheduleFor($this->employee, calendarDate('2026-11-16'));

        expect($resolved->source)->toBe(ScheduleSource::Company)
            ->and($resolved->schedule->id)->toBe($this->company->id);
    });

    it('returns null when no rule covers the date', function () {
        ScheduleAssignment::query()->delete();

        expect(workCalendar()->scheduleFor($this->employee, calendarDate('2026-11-16')))->toBeNull()
            ->and(workCalendar()->hoursFor($this->employee, calendarDate('2026-11-16')))->toBeNull();
    });

    it('uses the nearest ancestor department assignment', function () {
        $rootSchedule = WorkSchedule::factory()->create();
        $middleSchedule = WorkSchedule::factory()->create();
        ScheduleAssignment::factory()->forDepartment($this->root)->create(['work_schedule_id' => $rootSchedule->id]);
        ScheduleAssignment::factory()->forDepartment($this->middle)->create(['work_schedule_id' => $middleSchedule->id]);

        $resolved = workCalendar()->scheduleFor($this->employee, calendarDate('2026-11-16'));

        expect($resolved->source)->toBe(ScheduleSource::Department)
            ->and($resolved->schedule->id)->toBe($middleSchedule->id)
            ->and($resolved->assignment->department_id)->toBe($this->middle->id);
    });

    it('prefers the own department over ancestors', function () {
        $leafSchedule = WorkSchedule::factory()->create();
        ScheduleAssignment::factory()->forDepartment($this->root)->create();
        ScheduleAssignment::factory()->forDepartment($this->leaf)->create(['work_schedule_id' => $leafSchedule->id]);

        expect(workCalendar()->scheduleFor($this->employee, calendarDate('2026-11-16'))->schedule->id)->toBe($leafSchedule->id);
    });

    it('prefers the employee assignment over department and company', function () {
        $own = WorkSchedule::factory()->create();
        ScheduleAssignment::factory()->forDepartment($this->leaf)->create();
        ScheduleAssignment::factory()->forEmployee($this->employee)->create(['work_schedule_id' => $own->id]);

        $resolved = workCalendar()->scheduleFor($this->employee, calendarDate('2026-11-16'));

        expect($resolved->source)->toBe(ScheduleSource::Employee)
            ->and($resolved->schedule->id)->toBe($own->id);
    });

    it('only uses assignments whose effective dates cover the date', function () {
        $past = WorkSchedule::factory()->create();
        $future = WorkSchedule::factory()->create();
        ScheduleAssignment::factory()->forEmployee($this->employee)->create([
            'work_schedule_id' => $past->id, 'effective_from' => '2026-01-01', 'effective_to' => '2026-11-15',
        ]);
        ScheduleAssignment::factory()->forEmployee($this->employee)->create([
            'work_schedule_id' => $future->id, 'effective_from' => '2026-11-17',
        ]);

        expect(workCalendar()->scheduleFor($this->employee, calendarDate('2026-11-15'))->schedule->id)->toBe($past->id)
            ->and(workCalendar()->scheduleFor($this->employee, calendarDate('2026-11-16'))->source)->toBe(ScheduleSource::Company)
            ->and(workCalendar()->scheduleFor($this->employee, calendarDate('2026-11-17'))->schedule->id)->toBe($future->id);
    });

    it('ignores other departments and employees', function () {
        $other = Department::factory()->create();
        ScheduleAssignment::factory()->forDepartment($other)->create();
        ScheduleAssignment::factory()->forEmployee(Employee::factory()->create())->create();

        expect(workCalendar()->scheduleFor($this->employee, calendarDate('2026-11-16'))->source)->toBe(ScheduleSource::Company);
    });

    it('still resolves an existing assignment of an inactive schedule', function () {
        $this->company->update(['is_active' => false]);

        expect(workCalendar()->scheduleFor($this->employee, calendarDate('2026-11-16'))->schedule->id)->toBe($this->company->id);
    });

    it('lets an override for everyone win over an employee assignment', function () {
        ScheduleAssignment::factory()->forEmployee($this->employee)->create();
        $ramadan = WorkSchedule::factory()->create();
        $override = makeScheduleOverride($ramadan, '2026-11-16', '2026-11-18');

        $resolved = workCalendar()->scheduleFor($this->employee, calendarDate('2026-11-17'));

        expect($resolved->source)->toBe(ScheduleSource::Override)
            ->and($resolved->override->id)->toBe($override->id)
            ->and($resolved->schedule->id)->toBe($ramadan->id)
            ->and(workCalendar()->scheduleFor($this->employee, calendarDate('2026-11-19'))->source)->toBe(ScheduleSource::Employee);
    });

    it('applies an override targeting an ancestor department to its whole subtree', function () {
        makeScheduleOverride(WorkSchedule::factory()->create(), '2026-11-16', '2026-11-18', ['departments' => [$this->root]]);

        expect(workCalendar()->scheduleFor($this->employee, calendarDate('2026-11-16'))->source)->toBe(ScheduleSource::Override);
    });

    it('does not apply an override targeting other departments or employees', function () {
        makeScheduleOverride(WorkSchedule::factory()->create(), '2026-11-16', '2026-11-18', [
            'departments' => [Department::factory()->create()],
            'employees' => [Employee::factory()->inDepartment($this->root)->create()],
        ]);

        expect(workCalendar()->scheduleFor($this->employee, calendarDate('2026-11-16'))->source)->toBe(ScheduleSource::Company);
    });

    it('picks the most specific override: employee > nearer department > farther department > everyone', function () {
        $everyone = makeScheduleOverride(WorkSchedule::factory()->create(), '2026-11-01', '2026-11-30');
        $rootOverride = makeScheduleOverride(WorkSchedule::factory()->create(), '2026-11-01', '2026-11-30', ['departments' => [$this->root]]);
        $middleOverride = makeScheduleOverride(WorkSchedule::factory()->create(), '2026-11-10', '2026-11-30', ['departments' => [$this->middle]]);
        $employeeOverride = makeScheduleOverride(WorkSchedule::factory()->create(), '2026-11-16', '2026-11-16', ['employees' => [$this->employee]]);

        expect(workCalendar()->scheduleFor($this->employee, calendarDate('2026-11-16'))->override->id)->toBe($employeeOverride->id)
            ->and(workCalendar()->scheduleFor($this->employee, calendarDate('2026-11-17'))->override->id)->toBe($middleOverride->id)
            ->and(workCalendar()->scheduleFor($this->employee, calendarDate('2026-11-05'))->override->id)->toBe($rootOverride->id);

        $outsider = Employee::factory()->create();
        expect(workCalendar()->scheduleFor($outsider, calendarDate('2026-11-05'))->override->id)->toBe($everyone->id);
    });

    it('breaks override ties by the latest start date', function () {
        makeScheduleOverride(WorkSchedule::factory()->create(), '2026-11-01', '2026-11-30');
        $later = makeScheduleOverride(WorkSchedule::factory()->create(), '2026-11-10', '2026-11-20');

        expect(workCalendar()->scheduleFor($this->employee, calendarDate('2026-11-16'))->override->id)->toBe($later->id);
    });

    it('breaks override ties with the same start date by the latest created_at, then the highest id', function () {
        $newer = makeScheduleOverride(WorkSchedule::factory()->create(), '2026-11-10', '2026-11-20');
        $older = makeScheduleOverride(WorkSchedule::factory()->create(), '2026-11-10', '2026-11-25');
        $newer->forceFill(['created_at' => '2026-11-02 09:00:00'])->save();
        $older->forceFill(['created_at' => '2026-11-01 09:00:00'])->save();

        expect(workCalendar()->scheduleFor($this->employee, calendarDate('2026-11-16'))->override->id)->toBe($newer->id);

        $older->forceFill(['created_at' => '2026-11-02 09:00:00'])->save();
        $highestId = collect([$newer->id, $older->id])->sort()->last();

        expect(workCalendar()->scheduleFor($this->employee, calendarDate('2026-11-16'))->override->id)->toBe($highestId);
    });

    it('resolves the same override whatever the insertion order (deterministic ties)', function () {
        $first = makeScheduleOverride(WorkSchedule::factory()->create(), '2026-11-10', '2026-11-20');
        $second = makeScheduleOverride(WorkSchedule::factory()->create(), '2026-11-10', '2026-11-20');
        $first->forceFill(['created_at' => '2026-11-01 09:00:00'])->save();
        $second->forceFill(['created_at' => '2026-11-01 09:00:00'])->save();
        $expected = collect([$first->id, $second->id])->sort()->last();

        foreach (range(1, 5) as $ignored) {
            expect(workCalendar()->scheduleFor($this->employee, calendarDate('2026-11-16'))->override->id)->toBe($expected);
        }
    });
});

describe('working hours', function () {
    beforeEach(function () {
        $this->employee = Employee::factory()->create();
    });

    it('returns start and end datetimes on a working day', function () {
        ScheduleAssignment::factory()->create(['work_schedule_id' => WorkSchedule::factory()->withHours('08:00', '16:00')->create()->id]);

        $hours = workCalendar()->hoursFor($this->employee, calendarDate('2026-11-16'));

        expect($hours->startsAt->toDateTimeString())->toBe('2026-11-16 08:00:00')
            ->and($hours->endsAt->toDateTimeString())->toBe('2026-11-16 16:00:00')
            ->and($hours->crossesMidnight)->toBeFalse()
            ->and($hours->durationInMinutes())->toBe(480);
    });

    it('returns null on weekends, holidays and weekdays without hours', function () {
        ScheduleAssignment::factory()->create([
            'work_schedule_id' => WorkSchedule::factory()->withHours(weekdays: [0, 1, 2, 3])->create()->id,
        ]);
        makeHoliday('2026-11-17');

        expect(workCalendar()->hoursFor($this->employee, calendarDate('2026-11-20')))->toBeNull()  // Friday
            ->and(workCalendar()->hoursFor($this->employee, calendarDate('2026-11-17')))->toBeNull()  // holiday
            ->and(workCalendar()->hoursFor($this->employee, calendarDate('2026-11-19')))->toBeNull()  // Thursday, no hours
            ->and(workCalendar()->hoursFor($this->employee, calendarDate('2026-11-18')))->not->toBeNull();
    });

    it('ends a night shift on the next day and keeps it on its start day', function () {
        ScheduleAssignment::factory()->create([
            'work_schedule_id' => WorkSchedule::factory()->withHours('22:00', '06:00', [4], crossesMidnight: true)->create()->id,
        ]);

        $hours = workCalendar()->hoursFor($this->employee, calendarDate('2026-11-19'));

        expect($hours->startsAt->toDateTimeString())->toBe('2026-11-19 22:00:00')
            ->and($hours->endsAt->toDateTimeString())->toBe('2026-11-20 06:00:00')
            ->and($hours->crossesMidnight)->toBeTrue()
            ->and($hours->durationInMinutes())->toBe(480)
            ->and(workCalendar()->hoursFor($this->employee, calendarDate('2026-11-20')))->toBeNull();
    });

    it('uses the hours version in effect on each date, and none before the first version', function () {
        $schedule = WorkSchedule::factory()
            ->withHours('08:00', '16:00', effectiveFrom: '2026-11-10')
            ->withHours('09:00', '13:00', [0, 1], effectiveFrom: '2026-11-18')
            ->create();
        ScheduleAssignment::factory()->create(['work_schedule_id' => $schedule->id]);

        expect(workCalendar()->hoursFor($this->employee, calendarDate('2026-11-09')))->toBeNull()                  // before any version
            ->and(workCalendar()->hoursFor($this->employee, calendarDate('2026-11-16'))->startsAt->format('H:i'))->toBe('08:00')
            ->and(workCalendar()->hoursFor($this->employee, calendarDate('2026-11-17'))->startsAt->format('H:i'))->toBe('08:00')
            ->and(workCalendar()->hoursFor($this->employee, calendarDate('2026-11-18')))->toBeNull()               // Wednesday: no hours in the new version
            ->and(workCalendar()->hoursFor($this->employee, calendarDate('2026-11-22'))->startsAt->format('H:i'))->toBe('09:00')
            ->and(workCalendar()->hoursFor($this->employee, calendarDate('2026-11-22'))->endsAt->format('H:i'))->toBe('13:00');
    });

    it('uses the override schedule hours during the override', function () {
        ScheduleAssignment::factory()->create(['work_schedule_id' => WorkSchedule::factory()->withHours('08:00', '16:00')->create()->id]);
        makeScheduleOverride(WorkSchedule::factory()->withHours('09:00', '14:00')->create(), '2026-11-16', '2026-11-18');

        expect(workCalendar()->hoursFor($this->employee, calendarDate('2026-11-16'))->startsAt->format('H:i'))->toBe('09:00')
            ->and(workCalendar()->hoursFor($this->employee, calendarDate('2026-11-19'))->startsAt->format('H:i'))->toBe('08:00');
    });
});

describe('assigned schedule, company schedule and weekly minutes (part-time ratios)', function () {
    beforeEach(function () {
        $this->department = Department::factory()->create();
        $this->employee = Employee::factory()->inDepartment($this->department)->create();
    });

    it('resolves the assigned schedule while ignoring overrides', function () {
        $company = WorkSchedule::factory()->withHours()->create();
        ScheduleAssignment::factory()->create(['work_schedule_id' => $company->id]);
        $partTime = WorkSchedule::factory()->withHours('08:00', '12:00', [0, 1, 2])->create();
        ScheduleAssignment::factory()->forEmployee($this->employee)->create(['work_schedule_id' => $partTime->id]);
        makeScheduleOverride(WorkSchedule::factory()->withHours('09:00', '14:00')->create(), '2026-11-01', '2026-11-30');

        $assigned = workCalendar()->assignedScheduleFor($this->employee, calendarDate('2026-11-16'));

        expect(workCalendar()->scheduleFor($this->employee, calendarDate('2026-11-16'))->source)->toBe(ScheduleSource::Override)
            ->and($assigned->source)->toBe(ScheduleSource::Employee)
            ->and($assigned->schedule->id)->toBe($partTime->id)
            ->and($assigned->override)->toBeNull();
    });

    it('follows the same precedence as scheduleFor: department chain, then company', function () {
        $company = WorkSchedule::factory()->create();
        ScheduleAssignment::factory()->create(['work_schedule_id' => $company->id]);

        expect(workCalendar()->assignedScheduleFor($this->employee, calendarDate('2026-11-16'))->source)->toBe(ScheduleSource::Company);

        ScheduleAssignment::factory()->forDepartment($this->department)->create();

        expect(workCalendar()->assignedScheduleFor($this->employee, calendarDate('2026-11-16'))->source)->toBe(ScheduleSource::Department);
    });

    it('returns null when nothing is assigned', function () {
        expect(workCalendar()->assignedScheduleFor($this->employee, calendarDate('2026-11-16')))->toBeNull()
            ->and(workCalendar()->companyScheduleOn(calendarDate('2026-11-16')))->toBeNull();
    });

    it('returns the company-level schedule on a date, whatever the employee assignments', function () {
        $old = WorkSchedule::factory()->create();
        $new = WorkSchedule::factory()->create();
        ScheduleAssignment::factory()->create(['work_schedule_id' => $old->id, 'effective_from' => '2026-01-01', 'effective_to' => '2026-11-30']);
        ScheduleAssignment::factory()->create(['work_schedule_id' => $new->id, 'effective_from' => '2026-12-01', 'effective_to' => null]);
        ScheduleAssignment::factory()->forEmployee($this->employee)->create();

        expect(workCalendar()->companyScheduleOn(calendarDate('2026-11-30'))->schedule->id)->toBe($old->id)
            ->and(workCalendar()->companyScheduleOn(calendarDate('2026-12-01'))->schedule->id)->toBe($new->id)
            ->and(workCalendar()->companyScheduleOn(calendarDate('2026-12-01'))->source)->toBe(ScheduleSource::Company);
    });

    it('sums the weekly minutes of the version in effect on the date, night shifts included', function () {
        $schedule = WorkSchedule::factory()
            ->withHours('08:00', '16:00', [6, 0, 1, 2, 3, 4], effectiveFrom: '2026-01-01')   // 6 × 480
            ->withHours('08:00', '12:30', [0, 1], effectiveFrom: '2026-12-01')               // 2 × 270
            ->withHours('22:00', '06:00', [2], crossesMidnight: true, effectiveFrom: '2026-12-01') // + 480
            ->create();

        expect(workCalendar()->weeklyMinutes($schedule, calendarDate('2025-12-31')))->toBe(0)
            ->and(workCalendar()->weeklyMinutes($schedule, calendarDate('2026-11-30')))->toBe(2880)
            ->and(workCalendar()->weeklyMinutes($schedule, calendarDate('2026-12-01')))->toBe(1020);
    });

    it('gives 0 weekly minutes for a version without hours', function () {
        $schedule = WorkSchedule::factory()->create();
        $schedule->versions()->create(['effective_from' => '2026-01-01']);

        expect(workCalendar()->weeklyMinutes($schedule->refresh(), calendarDate('2026-11-16')))->toBe(0);
    });
});

describe('schedulesBetween (batched scheduleFor)', function () {
    beforeEach(function () {
        $this->root = Department::factory()->create();
        $this->leaf = Department::factory()->childOf($this->root)->create();
        $this->employee = Employee::factory()->inDepartment($this->leaf)->create();

        // Company until 14 Nov, then a department assignment (root) and, from 20 Nov, an employee assignment.
        $company = WorkSchedule::factory()->withHours('08:00', '16:00')->create();
        ScheduleAssignment::factory()->create(['work_schedule_id' => $company->id, 'effective_from' => '2026-01-01', 'effective_to' => '2026-11-14']);
        $rootSchedule = WorkSchedule::factory()
            ->withHours('07:00', '15:00', effectiveFrom: '2026-01-01')
            ->withHours('09:00', '17:00', effectiveFrom: '2026-11-18') // version change inside the range
            ->create();
        ScheduleAssignment::factory()->forDepartment($this->root)->create(['work_schedule_id' => $rootSchedule->id, 'effective_from' => '2026-11-15']);
        ScheduleAssignment::factory()->forEmployee($this->employee)->create([
            'work_schedule_id' => WorkSchedule::factory()->withHours('10:00', '14:00')->create()->id,
            'effective_from' => '2026-11-20', 'effective_to' => '2026-11-25',
        ]);

        // Ramadan for everyone, a more specific override for the root department, and a tie on the same start.
        makeScheduleOverride(WorkSchedule::factory()->withHours('09:00', '14:00')->create(), '2026-11-05', '2026-11-12');
        makeScheduleOverride(WorkSchedule::factory()->withHours('09:30', '13:30')->create(), '2026-11-08', '2026-11-10', ['departments' => [$this->root]]);
        makeScheduleOverride(WorkSchedule::factory()->withHours('08:30', '12:30')->create(), '2026-11-22', '2026-11-23');
        makeScheduleOverride(WorkSchedule::factory()->withHours('08:45', '12:45')->create(), '2026-11-22', '2026-11-23');
    });

    it('gives exactly the same result as scheduleFor() for every date of the range', function () {
        $batch = workCalendar()->schedulesBetween($this->employee, calendarDate('2026-10-30'), calendarDate('2026-11-30'));

        expect(array_keys($batch))->toHaveCount(32)
            ->and(array_key_first($batch))->toBe('2026-10-30')
            ->and(array_key_last($batch))->toBe('2026-11-30');

        $describe = fn (?ResolvedSchedule $r, string $date): ?array => $r === null ? null : [
            'source' => $r->source,
            'schedule' => $r->schedule->id,
            'override' => $r->override?->id,
            'assignment' => $r->assignment?->id,
            'hours' => workCalendar()->hoursOf($r, calendarDate($date))?->startsAt->format('H:i'),
        ];

        foreach ($batch as $date => $resolved) {
            expect($describe($resolved, $date))->toBe($describe(workCalendar()->scheduleFor($this->employee, calendarDate($date)), $date), "date {$date}");
        }

        // Spot checks of the scenario.
        expect($batch['2026-11-09']->source)->toBe(ScheduleSource::Override)
            ->and($batch['2026-11-16']->source)->toBe(ScheduleSource::Department)
            ->and(workCalendar()->hoursOf($batch['2026-11-17'], calendarDate('2026-11-17'))->startsAt->format('H:i'))->toBe('07:00')
            ->and(workCalendar()->hoursOf($batch['2026-11-19'], calendarDate('2026-11-19'))->startsAt->format('H:i'))->toBe('09:00')
            ->and($batch['2026-11-21']->source)->toBe(ScheduleSource::Employee)
            ->and($batch['2026-11-30']->source)->toBe(ScheduleSource::Department);
    });

    it('runs a constant number of queries, whatever the length of the range', function () {
        $count = function (string $to): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            workCalendar()->schedulesBetween($this->employee, calendarDate('2026-11-01'), calendarDate($to));
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };

        $week = $count('2026-11-07');
        $month = $count('2026-11-30');

        expect($month)->toBe($week)->toBeLessThanOrEqual(15);
    });

    it('returns an empty array for an inverted range', function () {
        expect(workCalendar()->schedulesBetween($this->employee, calendarDate('2026-11-10'), calendarDate('2026-11-01')))->toBe([]);
    });
});
