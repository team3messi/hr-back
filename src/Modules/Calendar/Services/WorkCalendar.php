<?php

declare(strict_types=1);

namespace Modules\Calendar\Services;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Calendar\Enums\AssignmentScope;
use Modules\Calendar\Enums\ScheduleSource;
use Modules\Calendar\Exceptions\NoWorkingDayFound;
use Modules\Calendar\Models\Holiday;
use Modules\Calendar\Models\ScheduleAssignment;
use Modules\Calendar\Models\ScheduleOverride;
use Modules\Calendar\Models\WorkSchedule;
use Modules\Calendar\Models\WorkScheduleDay;
use Modules\Calendar\Models\WorkScheduleVersion;
use Modules\Employees\Models\Employee;
use Modules\Shared\Services\Settings;
use stdClass;

/**
 * The single source of truth for company working days and employees' working hours.
 *
 * Working days (P1): a date is a company working day when it is neither a weekend day (from
 * settings) nor inside a holiday. Used for deadlines such as "3 working days".
 *
 * Holidays: company-wide full days, single day or range. A `repeats_yearly` holiday recurs on the
 * same month/day range every year from the year of its starts_on onward; a range that wraps the
 * year (e.g. 31 Dec – 1 Jan) recurs too, and 29 February only exists in leap years. A repeating
 * holiday is at most 31 days long (owner decision), so it can never cover the whole year.
 *
 * Schedule resolution for an employee on a date (only rules whose dates cover the date count):
 *  1. Override (e.g. Ramadan): one that applies to everyone, targets the employee, or targets the
 *     employee's department or any ancestor of it (S8). When several apply, the most specific wins:
 *     employee target > department target (nearer department > farther ancestor) > applies_to_everyone;
 *     a tie goes to the latest starts_on, then the most recently created (created_at, then id).
 *  2. Employee assignment.
 *  3. Department assignment of the employee's department, else of the nearest ancestor that has one (S8).
 *  4. Company assignment.
 *
 * Working hours: none on non-working days. They come from the schedule version in effect on the
 * date (latest effective_from on or before it; no version yet = no hours). A night shift
 * (crosses_midnight) ends on the next calendar day and belongs to the day it starts (Q35c).
 */
final readonly class WorkCalendar
{
    /** Safety limit: day scanning stops with NoWorkingDayFound after this many consecutive non-working days. */
    public const int MAX_SCAN_DAYS = 3660;

    public function __construct(private Settings $settings) {}

    /** @return list<int> Carbon day numbers (0 = Sunday ... 6 = Saturday). */
    public function weekendDays(): array
    {
        return $this->settings->weekendDays();
    }

    public function isWeekend(CarbonInterface $date): bool
    {
        return in_array($date->dayOfWeek, $this->weekendDays(), true);
    }

    public function isHoliday(CarbonInterface $date): bool
    {
        return $this->holidaysOn($date)->isNotEmpty();
    }

    /** @return Collection<int, Holiday> Holidays covering the date, earliest start first. */
    public function holidaysOn(CarbonInterface $date): Collection
    {
        $day = $this->day($date);

        return $this->holidaysBetween($day, $day)->get($day->toDateString(), collect());
    }

    public function isWorkingDay(CarbonInterface $date): bool
    {
        return ! $this->isWeekend($date) && ! $this->isHoliday($date);
    }

    /**
     * The date $days working days after $date ($date itself is not counted). Negative values go back.
     * With 0, returns $date itself.
     *
     * @throws NoWorkingDayFound when no working day exists within MAX_SCAN_DAYS consecutive days
     */
    public function addWorkingDays(CarbonInterface $date, int $days): CarbonImmutable
    {
        $current = $this->day($date);

        if ($days === 0) {
            return $current;
        }

        if (count(array_unique($this->weekendDays())) >= 7) {
            throw NoWorkingDayFound::allWeekend();
        }

        $step = $days > 0 ? 1 : -1;
        $remaining = abs($days);
        // Load holidays window by window instead of one query per day.
        $windowDays = max(31, $remaining * 2);
        $nonWorkingInARow = 0;

        while (true) {
            $windowEnd = $current->addDays($step * $windowDays);
            [$from, $to] = $step > 0 ? [$current->addDay(), $windowEnd] : [$windowEnd, $current->subDay()];
            $holidays = $this->holidaysBetween($from, $to);

            for ($i = 0; $i < $windowDays; $i++) {
                $current = $current->addDays($step);

                if ($this->isWeekend($current) || $holidays->has($current->toDateString())) {
                    if (++$nonWorkingInARow >= self::MAX_SCAN_DAYS) {
                        throw NoWorkingDayFound::afterScanning(self::MAX_SCAN_DAYS, $current->toDateString());
                    }

                    continue;
                }

                $nonWorkingInARow = 0;
                $remaining--;

                if ($remaining === 0) {
                    return $current;
                }
            }
        }
    }

    /** Number of working days from $from to $to, both inclusive (0 if $to is before $from). */
    public function workingDaysBetween(CarbonInterface $from, CarbonInterface $to): int
    {
        return count(array_filter($this->daysBetween($from, $to), fn (array $day): bool => $day['is_working_day']));
    }

    /**
     * Calendar of every date from $from to $to (inclusive).
     *
     * @return list<array{date: CarbonImmutable, is_weekend: bool, is_holiday: bool, holidays: Collection<int, Holiday>, is_working_day: bool}>
     */
    public function daysBetween(CarbonInterface $from, CarbonInterface $to): array
    {
        $from = $this->day($from);
        $to = $this->day($to);

        if ($to->lessThan($from)) {
            return [];
        }

        $holidays = $this->holidaysBetween($from, $to);
        $days = [];

        for ($date = $from; $date->lessThanOrEqualTo($to); $date = $date->addDay()) {
            $onDate = $holidays->get($date->toDateString(), collect());
            $isWeekend = $this->isWeekend($date);

            $days[] = [
                'date' => $date,
                'is_weekend' => $isWeekend,
                'is_holiday' => $onDate->isNotEmpty(),
                'holidays' => $onDate,
                'is_working_day' => ! $isWeekend && $onDate->isEmpty(),
            ];
        }

        return $days;
    }

    /** The schedule that applies to the employee on the date, or null if no rule covers it. */
    public function scheduleFor(Employee $employee, CarbonInterface $date): ?ResolvedSchedule
    {
        $day = $this->day($date)->toDateString();
        $departmentChain = $this->departmentChain($employee->department_id);

        $override = $this->overrideFor($employee, $day, $departmentChain);

        if ($override instanceof ScheduleOverride) {
            return new ResolvedSchedule($override->schedule, ScheduleSource::Override, override: $override);
        }

        return $this->assignedSchedule($employee, $day, $departmentChain);
    }

    /**
     * The employee's ASSIGNED schedule on the date (employee > department chain > company), ignoring
     * overrides such as Ramadan. Used where temporary overrides must not count, e.g. part-time ratios (D8).
     */
    public function assignedScheduleFor(Employee $employee, CarbonInterface $date): ?ResolvedSchedule
    {
        return $this->assignedSchedule($employee, $this->day($date)->toDateString(), $this->departmentChain($employee->department_id));
    }

    /**
     * scheduleFor() for every date from $from to $to (both included), keyed by Y-m-d, with the same precedence and
     * results, but loading the department chain, the overrides and assignments overlapping the range, and their
     * schedules' versions + days ONCE (a constant number of queries, whatever the length of the range).
     *
     * @return array<string, ResolvedSchedule|null>
     */
    public function schedulesBetween(Employee $employee, CarbonInterface $from, CarbonInterface $to): array
    {
        $from = $this->day($from);
        $to = $this->day($to);

        if ($to->lessThan($from)) {
            return [];
        }

        $departmentChain = $this->departmentChain($employee->department_id);
        [$first, $last] = [$from->toDateString(), $to->toDateString()];

        $overrides = ScheduleOverride::query()
            ->with(['schedule.versions.days', 'targets'])
            ->where('approval_status', ScheduleOverride::APPROVED) // H-31: a pending override never applies
            ->whereDate('starts_on', '<=', $last)
            ->whereDate('ends_on', '>=', $first)
            ->where(fn (Builder $query) => $query
                ->where('applies_to_everyone', true)
                ->orWhereHas('targets', fn (Builder $q) => $q
                    ->where('employee_id', $employee->id)
                    ->orWhereIn('department_id', $departmentChain)))
            ->get();

        $assignments = ScheduleAssignment::query()
            ->with('schedule.versions.days')
            ->overlapping($first, $last)
            ->where(fn (Builder $query) => $query
                ->where('scope', AssignmentScope::Company)
                ->orWhere('employee_id', $employee->id)
                ->orWhereIn('department_id', $departmentChain))
            ->get();

        $result = [];

        for ($date = $from; $date->lessThanOrEqualTo($to); $date = $date->addDay()) {
            $day = $date->toDateString();

            $override = $this->pickOverride(
                $overrides->filter(fn (ScheduleOverride $o): bool => $o->starts_on->toDateString() <= $day && $o->ends_on->toDateString() >= $day)->values(),
                $employee,
                $departmentChain,
            );

            $result[$day] = $override instanceof ScheduleOverride
                ? new ResolvedSchedule($override->schedule, ScheduleSource::Override, override: $override)
                : $this->pickAssigned(
                    $assignments->filter(fn (ScheduleAssignment $a): bool => $a->effective_from->toDateString() <= $day
                        && ($a->effective_to === null || $a->effective_to->toDateString() >= $day))->values(),
                    $departmentChain,
                );
        }

        return $result;
    }

    /** The company-level assignment's schedule on the date (the full-time reference), or null. */
    public function companyScheduleOn(CarbonInterface $date): ?ResolvedSchedule
    {
        $assignment = ScheduleAssignment::query()
            ->with('schedule.versions.days')
            ->coveringDate($this->day($date)->toDateString())
            ->where('scope', AssignmentScope::Company)
            ->first();

        return $assignment instanceof ScheduleAssignment
            ? new ResolvedSchedule($assignment->schedule, ScheduleSource::Company, assignment: $assignment)
            : null;
    }

    /**
     * Total scheduled minutes per week in the schedule's hours version in effect on the date (night shifts
     * count their full length across midnight); 0 when no version applies yet. Weekends and holidays are not
     * subtracted: this is the weekly pattern, not a specific week.
     */
    public function weeklyMinutes(WorkSchedule $schedule, CarbonInterface $date): int
    {
        $version = $schedule->versionOn($this->day($date));

        if (! $version instanceof WorkScheduleVersion) {
            return 0;
        }

        return $version->days->sum(fn (WorkScheduleDay $day): int => $this->dayMinutes($day));
    }

    /** @param  list<string>  $departmentChain */
    private function assignedSchedule(Employee $employee, string $day, array $departmentChain): ?ResolvedSchedule
    {
        $assignments = ScheduleAssignment::query()
            ->with('schedule.versions.days')
            ->coveringDate($day)
            ->where(fn (Builder $query) => $query
                ->where('scope', AssignmentScope::Company)
                ->orWhere('employee_id', $employee->id)
                ->orWhereIn('department_id', $departmentChain))
            ->get();

        return $this->pickAssigned($assignments, $departmentChain);
    }

    /**
     * The assignment that wins among those covering one date: employee > department chain (nearest first) > company.
     *
     * @param  Collection<int, ScheduleAssignment>  $assignments  covering the date, for this employee
     * @param  list<string>  $departmentChain
     */
    private function pickAssigned(Collection $assignments, array $departmentChain): ?ResolvedSchedule
    {
        $employeeAssignment = $assignments->first(fn (ScheduleAssignment $a): bool => $a->scope === AssignmentScope::Employee);

        if ($employeeAssignment instanceof ScheduleAssignment) {
            return new ResolvedSchedule($employeeAssignment->schedule, ScheduleSource::Employee, assignment: $employeeAssignment);
        }

        foreach ($departmentChain as $departmentId) {
            $departmentAssignment = $assignments->first(
                fn (ScheduleAssignment $a): bool => $a->scope === AssignmentScope::Department && $a->department_id === $departmentId,
            );

            if ($departmentAssignment instanceof ScheduleAssignment) {
                return new ResolvedSchedule($departmentAssignment->schedule, ScheduleSource::Department, assignment: $departmentAssignment);
            }
        }

        $companyAssignment = $assignments->first(fn (ScheduleAssignment $a): bool => $a->scope === AssignmentScope::Company);

        return $companyAssignment instanceof ScheduleAssignment
            ? new ResolvedSchedule($companyAssignment->schedule, ScheduleSource::Company, assignment: $companyAssignment)
            : null;
    }

    /** The employee's working hours on the date, or null on non-working days or days without hours. */
    public function hoursFor(Employee $employee, CarbonInterface $date): ?WorkingHours
    {
        $day = $this->day($date);

        if (! $this->isWorkingDay($day)) {
            return null;
        }

        $resolved = $this->scheduleFor($employee, $day);

        return $resolved instanceof ResolvedSchedule ? $this->hoursOf($resolved, $day) : null;
    }

    /** Hours of an already resolved schedule on the date (ignores working-day status). */
    public function hoursOf(ResolvedSchedule $resolved, CarbonInterface $date): ?WorkingHours
    {
        $day = $this->day($date);

        $version = $resolved->schedule->versionOn($day);

        if (! $version instanceof WorkScheduleVersion) {
            return null;
        }

        $scheduleDay = $version->days->first(fn (WorkScheduleDay $d): bool => $d->weekday === $day->dayOfWeek);

        if (! $scheduleDay instanceof WorkScheduleDay) {
            return null;
        }

        $startsAt = $day->setTimeFromTimeString($scheduleDay->starts_at);
        $endsAt = ($scheduleDay->crosses_midnight ? $day->addDay() : $day)->setTimeFromTimeString($scheduleDay->ends_at);

        return new WorkingHours($startsAt, $endsAt, $scheduleDay->crosses_midnight);
    }

    private function dayMinutes(WorkScheduleDay $day): int
    {
        $minutes = fn (string $time): int => (int) substr($time, 0, 2) * 60 + (int) substr($time, 3, 2);
        $length = $minutes($day->ends_at) - $minutes($day->starts_at);

        return $day->crosses_midnight ? $length + 24 * 60 : $length;
    }

    /**
     * Holidays covering each date between $from and $to, keyed by Y-m-d.
     *
     * @return Collection<string, Collection<int, Holiday>>
     */
    private function holidaysBetween(CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        $holidays = Holiday::query()
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $q) => $q
                    ->where('starts_on', '<=', $to->toDateString())
                    ->where('ends_on', '>=', $from->toDateString()))
                ->orWhere(fn (Builder $q) => $q
                    ->where('repeats_yearly', true)
                    ->where('starts_on', '<=', $to->toDateString())))
            ->orderBy('starts_on')
            ->get();

        /** @var Collection<string, Collection<int, Holiday>> $map */
        $map = collect();

        if ($holidays->isEmpty()) {
            return $map;
        }

        for ($date = $from; $date->lessThanOrEqualTo($to); $date = $date->addDay()) {
            $matching = $holidays->filter(fn (Holiday $holiday): bool => $this->holidayCovers($holiday, $date))->values();

            if ($matching->isNotEmpty()) {
                $map->put($date->toDateString(), $matching);
            }
        }

        return $map;
    }

    private function holidayCovers(Holiday $holiday, CarbonImmutable $date): bool
    {
        $starts = $holiday->starts_on;
        $ends = $holiday->ends_on;
        $day = $date->toDateString();

        if ($starts->toDateString() <= $day && $day <= $ends->toDateString()) {
            return true;
        }

        if (! $holiday->repeats_yearly || $date->year < $starts->year) {
            return false;
        }

        $monthDay = $date->format('m-d');

        if ($starts->year === $ends->year) {
            return $starts->format('m-d') <= $monthDay && $monthDay <= $ends->format('m-d');
        }

        // Range wrapping the year end: the tail (Jan...) recurs from the year after the start.
        return $monthDay >= $starts->format('m-d')
            || ($monthDay <= $ends->format('m-d') && $date->year > $starts->year);
    }

    /** @param  list<string>  $departmentChain */
    private function overrideFor(Employee $employee, string $day, array $departmentChain): ?ScheduleOverride
    {
        $overrides = ScheduleOverride::query()
            ->with(['schedule.versions.days', 'targets'])
            ->where('approval_status', ScheduleOverride::APPROVED) // H-31: a pending override never applies
            ->activeOn($day)
            ->where(fn (Builder $query) => $query
                ->where('applies_to_everyone', true)
                ->orWhereHas('targets', fn (Builder $q) => $q
                    ->where('employee_id', $employee->id)
                    ->orWhereIn('department_id', $departmentChain)))
            ->get();

        return $this->pickOverride($overrides, $employee, $departmentChain);
    }

    /**
     * The most specific override among those active on one date (see the class rules).
     *
     * @param  Collection<int, ScheduleOverride>  $overrides
     * @param  list<string>  $departmentChain
     */
    private function pickOverride(Collection $overrides, Employee $employee, array $departmentChain): ?ScheduleOverride
    {
        $best = null;
        $bestRank = PHP_INT_MAX;

        foreach ($overrides as $override) {
            $rank = $this->overrideRank($override, $employee, $departmentChain);

            if ($best === null || $rank < $bestRank || ($rank === $bestRank && $this->isNewer($override, $best))) {
                $best = $override;
                $bestRank = $rank;
            }
        }

        return $best;
    }

    /** Tie-break between equally specific overrides: latest starts_on, then latest created_at, then highest id. */
    private function isNewer(ScheduleOverride $candidate, ScheduleOverride $current): bool
    {
        $key = fn (ScheduleOverride $override): array => [
            $override->starts_on->toDateString(),
            $override->created_at?->format('Y-m-d H:i:s.u') ?? '',
            $override->id,
        ];

        return $key($candidate) > $key($current);
    }

    /**
     * Lower is more specific: 0 = targets the employee, 1 + depth = targets a department at that
     * distance from the employee's own department, PHP_INT_MAX = applies to everyone.
     *
     * @param  list<string>  $departmentChain
     */
    private function overrideRank(ScheduleOverride $override, Employee $employee, array $departmentChain): int
    {
        if ($override->applies_to_everyone) {
            return PHP_INT_MAX;
        }

        $rank = PHP_INT_MAX;

        foreach ($override->targets as $target) {
            if ($target->employee_id === $employee->id) {
                return 0;
            }

            $depth = $target->department_id === null ? false : array_search($target->department_id, $departmentChain, true);

            if (is_int($depth)) {
                $rank = min($rank, 1 + $depth);
            }
        }

        return $rank;
    }

    /**
     * The department and its ancestors, nearest first.
     *
     * @return list<string>
     */
    private function departmentChain(string $departmentId): array
    {
        $rows = DB::select(<<<'SQL'
            WITH RECURSIVE chain AS (
                SELECT id, parent_id, 0 AS depth FROM departments WHERE id = ?
                UNION ALL
                SELECT d.id, d.parent_id, c.depth + 1 FROM departments d JOIN chain c ON d.id = c.parent_id
                WHERE c.depth < 1000
            )
            SELECT id FROM chain ORDER BY depth
        SQL, [$departmentId]);

        return array_values(array_filter(array_map(fn (stdClass $row): mixed => $row->id, $rows), is_string(...)));
    }

    private function day(CarbonInterface $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date->format('Y-m-d'))->startOfDay();
    }
}
