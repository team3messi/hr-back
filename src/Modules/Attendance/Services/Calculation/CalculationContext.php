<?php

declare(strict_types=1);

namespace Modules\Attendance\Services\Calculation;

use Carbon\CarbonImmutable;
use Modules\Attendance\Models\AttendancePunch;
use Modules\Calendar\Services\ResolvedSchedule;
use Modules\Calendar\Services\WorkCalendar;
use Modules\Calendar\Services\WorkingHours;
use Modules\Employees\Models\Employee;

/**
 * Per-run memo for one employee and a date range (one recalculation run): the range's weekend/holiday flags are
 * loaded once, the punches and the approved leave of the whole range in one query each, and the schedules of the
 * whole range (± 1 day for the punch windows) in one WorkCalendar::schedulesBetween() call (versions and days
 * preloaded, so hoursOf() costs no query).
 * Dates outside the preloaded range fall back to WorkCalendar.
 *
 * Build it AFTER taking the employee's attendance lock, so a run never writes data read before a newer run.
 */
final class CalculationContext
{
    /** @var array<string, array{weekend: bool, holiday: bool}> */
    private array $flags = [];

    /** @var array<string, ResolvedSchedule|null> */
    private array $resolved = [];

    /** @var list<CarbonImmutable> sorted valid punches */
    private array $punches;

    /** @var array<string, LeaveOnDay> */
    private array $leave;

    private CarbonImmutable $punchesFrom;

    private CarbonImmutable $punchesTo;

    public function __construct(
        private readonly WorkCalendar $calendar,
        public readonly Employee $employee,
        public readonly CarbonImmutable $from,
        public readonly CarbonImmutable $to,
    ) {
        foreach ($calendar->daysBetween($from->subDay(), $to->addDay()) as $day) {
            $this->flags[$day['date']->toDateString()] = ['weekend' => $day['is_weekend'], 'holiday' => $day['is_holiday']];
        }

        // The punch windows also need the schedules of the day before and the day after the range.
        $this->resolved = $calendar->schedulesBetween($employee, $from->subDay(), $to->addDay());

        // A night shift's window reaches into the next day; the window of $from starts the evening before.
        $this->punchesFrom = $from->subDay();
        $this->punchesTo = $to->addDays(2);
        $this->punches = $this->loadPunches($this->punchesFrom, $this->punchesTo);

        $this->leave = LeaveOnDay::forRange($employee, $from, $to);
    }

    public function isWeekend(CarbonImmutable $date): bool
    {
        return $this->flags[$date->toDateString()]['weekend'] ?? $this->calendar->isWeekend($date);
    }

    public function isHoliday(CarbonImmutable $date): bool
    {
        return $this->flags[$date->toDateString()]['holiday'] ?? $this->calendar->isHoliday($date);
    }

    public function schedule(CarbonImmutable $date): ?ResolvedSchedule
    {
        $key = $date->toDateString();

        if (! array_key_exists($key, $this->resolved)) {
            $this->resolved[$key] = $this->calendar->scheduleFor($this->employee, $date);
        }

        return $this->resolved[$key];
    }

    /** Working hours on a company working day (same rule as WorkCalendar::hoursFor), memoized. */
    public function hours(CarbonImmutable $date): ?WorkingHours
    {
        if ($this->isWeekend($date) || $this->isHoliday($date)) {
            return null;
        }

        $resolved = $this->schedule($date);

        return $resolved instanceof ResolvedSchedule ? $this->calendar->hoursOf($resolved, $date) : null;
    }

    /** @return list<CarbonImmutable> valid punches in [from, to), sorted */
    public function punchesBetween(CarbonImmutable $from, CarbonImmutable $to): array
    {
        if ($from < $this->punchesFrom || $to > $this->punchesTo) {
            return $this->loadPunches($from, $to);
        }

        return array_values(array_filter($this->punches, fn (CarbonImmutable $at): bool => $at >= $from && $at < $to));
    }

    public function leave(CarbonImmutable $date): LeaveOnDay
    {
        $key = $date->toDateString();

        if (isset($this->leave[$key])) {
            return $this->leave[$key];
        }

        // Inside the preloaded range a missing date simply has no approved leave.
        if ($date->betweenIncluded($this->from, $this->to)) {
            return new LeaveOnDay(false, []);
        }

        return LeaveOnDay::forRange($this->employee, $date, $date)[$key] ?? new LeaveOnDay(false, []);
    }

    /** @return list<CarbonImmutable> */
    private function loadPunches(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return array_values(AttendancePunch::query()->valid()
            ->where('employee_id', $this->employee->id)
            ->where('punched_at', '>=', $from)
            ->where('punched_at', '<', $to)
            ->orderBy('punched_at')
            ->pluck('punched_at')
            ->map(fn ($at): CarbonImmutable => CarbonImmutable::instance($at))
            ->all());
    }
}
