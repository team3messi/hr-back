<?php

declare(strict_types=1);

namespace Modules\Leave\Services;

use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use Modules\Calendar\Services\ResolvedSchedule;
use Modules\Calendar\Services\WorkCalendar;
use Modules\Calendar\Services\WorkingHours;
use Modules\Employees\Models\Employee;
use Modules\Leave\Enums\DayPart;
use Modules\Leave\Enums\LeaveCounting;
use Modules\Leave\Models\LeaveType;

/**
 * Counts what a leave consumes (R12c, E3, E11):
 *  - working_days types: company working days (WorkCalendar) on which the employee is scheduled (E3, I3):
 *    a working day where the employee's schedule (overrides included) has no hours is not deducted; an
 *    employee without any schedule falls back to every company working day;
 *  - calendar_days types (maternity): every day;
 *  - half day (first_half / second_half): 0.5, single-date requests of half-day types only;
 *  - minutes types (hourly): one date, the minutes between starts_at and ends_at (HH:MM), which must
 *    lie inside the employee's hours that day (WorkCalendar::hoursFor), on step boundaries.
 *    For a night shift, a time earlier than the shift start is on the next day.
 *
 * Shape errors are ValidationExceptions keyed by the request field (ends_on, day_part, starts_at...).
 * Rule checks (min/max, balance, timing, overlaps) are LeaveRules' job.
 */
final readonly class DayCounter
{
    /** Longest range that can be counted (calendar days). */
    public const int MAX_RANGE_DAYS = 366;

    public function __construct(private WorkCalendar $calendar) {}

    public function count(
        Employee $employee,
        LeaveType $type,
        CarbonImmutable $from,
        CarbonImmutable $to,
        DayPart $part = DayPart::Full,
        ?string $startsAt = null,
        ?string $endsAt = null,
    ): LeaveCount {
        $from = $from->startOfDay();
        $to = $to->startOfDay();

        if ($to->lt($from)) {
            throw ValidationException::withMessages(['ends_on' => __('leave.ends_before_starts')]);
        }

        if ($from->diffInDays($to) + 1 > self::MAX_RANGE_DAYS) {
            throw ValidationException::withMessages(['ends_on' => __('leave.range_too_long', ['days' => self::MAX_RANGE_DAYS])]);
        }

        if ($type->isHourly()) {
            return $this->countMinutes($employee, $type, $from, $to, $startsAt, $endsAt);
        }

        if ($part === DayPart::Hours) {
            throw ValidationException::withMessages(['day_part' => __('leave.day_part_invalid')]);
        }

        $half = $part === DayPart::FirstHalf || $part === DayPart::SecondHalf;

        if ($half && ! $type->allows_half_day) {
            throw ValidationException::withMessages(['day_part' => __('leave.half_day_not_allowed')]);
        }

        if ($half && ! $from->equalTo($to)) {
            throw ValidationException::withMessages(['day_part' => __('leave.half_day_single_date')]);
        }

        $days = [];

        foreach ($this->countedDates($employee, $type, $from, $to) as $date) {
            $days[] = new CountedDay($date, $part, $half ? 0.5 : 1.0);
        }

        if ($days === []) {
            throw ValidationException::withMessages(['starts_on' => __('leave.no_working_days')]);
        }

        return new LeaveCount($days, array_sum(array_map(fn (CountedDay $d): float => $d->amount, $days)));
    }

    /** @return list<CarbonImmutable> */
    private function countedDates(Employee $employee, LeaveType $type, CarbonImmutable $from, CarbonImmutable $to): array
    {
        if ($type->counting === LeaveCounting::CalendarDays) {
            $dates = [];

            for ($date = $from; $date->lte($to); $date = $date->addDay()) {
                $dates[] = $date;
            }

            return $dates;
        }

        $dates = [];

        foreach ($this->calendar->daysBetween($from, $to) as $day) {
            if (! $day['is_working_day']) {
                continue;
            }

            // E3 / I3: only the days the employee is scheduled to work are deducted.
            $resolved = $this->calendar->scheduleFor($employee, $day['date']);

            if ($resolved instanceof ResolvedSchedule && ! $this->calendar->hoursOf($resolved, $day['date']) instanceof WorkingHours) {
                continue;
            }

            $dates[] = $day['date'];
        }

        return $dates;
    }

    private function countMinutes(Employee $employee, LeaveType $type, CarbonImmutable $from, CarbonImmutable $to, ?string $startsAt, ?string $endsAt): LeaveCount
    {
        if (! $from->equalTo($to)) {
            throw ValidationException::withMessages(['ends_on' => __('leave.hourly_single_date')]);
        }

        $errors = [];

        foreach (['starts_at' => $startsAt, 'ends_at' => $endsAt] as $field => $value) {
            if ($value === null || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value) !== 1) {
                $errors[$field] = __('leave.time_required');
            }
        }

        if ($errors !== [] || $startsAt === null || $endsAt === null) {
            throw ValidationException::withMessages($errors);
        }

        $hours = $this->calendar->hoursFor($employee, $from);

        if (! $hours instanceof WorkingHours) {
            throw ValidationException::withMessages(['starts_on' => __('leave.not_scheduled')]);
        }

        $start = $this->onShift($hours, $from, $startsAt);
        $end = $this->onShift($hours, $from, $endsAt);
        $step = max(1, $type->step_minutes ?? 1);

        if ($start->lt($hours->startsAt) || $end->gt($hours->endsAt) || $end->lte($start)) {
            throw ValidationException::withMessages(['starts_at' => __('leave.outside_shift', [
                'from' => $hours->startsAt->format('H:i'),
                'to' => $hours->endsAt->format('H:i'),
            ])]);
        }

        if ($start->minute % $step !== 0 || $end->minute % $step !== 0) {
            throw ValidationException::withMessages(['starts_at' => __('leave.minutes_step', ['step' => $step])]);
        }

        $minutes = (float) $start->diffInMinutes($end);

        return new LeaveCount([new CountedDay($from, DayPart::Hours, $minutes)], $minutes, $start, $end);
    }

    /** The datetime of an HH:MM time within the shift that starts on $date (night shifts wrap past midnight). */
    private function onShift(WorkingHours $hours, CarbonImmutable $date, string $time): CarbonImmutable
    {
        $at = $date->setTimeFromTimeString($time);

        return $hours->crossesMidnight && $at->lt($hours->startsAt) ? $at->addDay() : $at;
    }
}
