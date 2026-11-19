<?php

declare(strict_types=1);

namespace Modules\Attendance\Services\Calculation;

use Carbon\CarbonImmutable;
use Modules\Attendance\Enums\DayStatus;
use Modules\Attendance\Models\AttendanceDay;
use Modules\Calendar\Services\ResolvedSchedule;
use Modules\Calendar\Services\WorkCalendar;
use Modules\Calendar\Services\WorkingHours;
use Modules\Employees\Models\Employee;
use Modules\Shared\Services\Settings;

/**
 * Computes ONE attendance_days row for an employee and a date (T9), from WorkCalendar, approved leave and the
 * valid (non-voided) punches attributed to the date (PunchWindow: first punch = in, last = out, A4).
 *
 * Status, in order: outside employment → no row (deleted); weekend; holiday; no working hours → not_scheduled;
 * approved full-day leave → on_leave; otherwise 0 punches → absent, 1 → incomplete (present, hours unknown, T4),
 * 2+ → present.
 *
 * Working days (all durations in WHOLE minutes, seconds dropped: 08:10:59 is 10 minutes late = within the grace):
 *  - late = minutes from the shift start to the first punch, early leave = from the last punch to the shift end,
 *    each minus the minutes covered by approved hourly leave (covered_by_leave_minutes), and counted in full
 *    only when above the grace (setting attendance_grace_minutes, A4);
 *  - overtime = minutes after the shift end, counted in full only above attendance_overtime_threshold_minutes
 *    (15; A6, recorded only); worked = last − first punch (no break deduction).
 * Weekend, holiday and not-scheduled days with 2+ punches: all worked minutes are overtime (no threshold).
 *
 * is_excused is always false here: it is reserved for a later HR decision on an absence (the column is kept).
 */
final readonly class DayCalculator
{
    public function __construct(
        private WorkCalendar $calendar,
        private PunchWindow $window,
        private Settings $settings,
    ) {}

    /**
     * Recomputes and stores the day (idempotent). Returns null when the date is outside the employment.
     * Pass the run's context to share its memoized data across dates.
     */
    public function calculate(Employee $employee, CarbonImmutable $date, ?CalculationContext $context = null): ?AttendanceDay
    {
        $day = $date->startOfDay();

        if (! $this->isEmployed($employee, $day)) {
            AttendanceDay::query()->where('employee_id', $employee->id)->whereDate('date', $day->toDateString())->delete();

            return null;
        }

        $context ??= new CalculationContext($this->calendar, $employee, $day, $day);

        return AttendanceDay::query()->updateOrCreate(
            ['employee_id' => $employee->id, 'date' => $day->toDateString()],
            [...$this->compute($employee, $day, $context), 'computed_at' => now()],
        );
    }

    /** @return array<string, mixed> the computed attendance_days columns (without computed_at) */
    public function compute(Employee $employee, CarbonImmutable $day, CalculationContext $context): array
    {
        [$from, $to] = $this->window->for($employee, $day, $context);
        $punches = $context->punchesBetween($from, $to);
        $first = $punches[0] ?? null;
        $last = count($punches) >= 2 ? $punches[count($punches) - 1] : null;
        $resolved = $context->schedule($day);

        $row = [
            'status' => DayStatus::Present,
            'is_excused' => false,
            'scheduled_start' => null,
            'scheduled_end' => null,
            'first_in' => $first,
            'last_out' => $last,
            'worked_minutes' => $first !== null && $last !== null ? $this->minutes($first, $last) : null,
            'late_minutes' => 0,
            'early_leave_minutes' => 0,
            'overtime_minutes' => 0,
            'covered_by_leave_minutes' => 0,
            'work_schedule_id' => $resolved instanceof ResolvedSchedule ? $resolved->schedule->id : null,
        ];

        $offDay = match (true) {
            $context->isWeekend($day) => DayStatus::Weekend,
            $context->isHoliday($day) => DayStatus::Holiday,
            default => null,
        };
        $hours = $offDay === null ? $context->hours($day) : null;

        if (! $hours instanceof WorkingHours) {
            return [...$row, 'status' => $offDay ?? DayStatus::NotScheduled, 'overtime_minutes' => $row['worked_minutes'] ?? 0];
        }

        $row = [...$row, 'scheduled_start' => $hours->startsAt, 'scheduled_end' => $hours->endsAt];
        $leave = $context->leave($day);

        if ($leave->fullDay) {
            return [...$row, 'status' => DayStatus::OnLeave];
        }

        if ($first === null) {
            return [...$row, 'status' => DayStatus::Absent];
        }

        if ($last === null) {
            return [...$row, 'status' => DayStatus::Incomplete];
        }

        return [...$row, ...$this->timing($first, $last, $hours, $leave->hourly, $day)];
    }

    /**
     * @param  list<array{0: string, 1: string}>  $hourlyLeave
     * @return array{late_minutes: int, early_leave_minutes: int, overtime_minutes: int, covered_by_leave_minutes: int}
     */
    private function timing(CarbonImmutable $first, CarbonImmutable $last, WorkingHours $shift, array $hourlyLeave, CarbonImmutable $day): array
    {
        $grace = $this->graceMinutes();
        $leave = array_map(fn (array $range): array => [$this->onShift($shift, $day, $range[0]), $this->onShift($shift, $day, $range[1])], $hourlyLeave);

        [$late, $lateCovered] = $first > $shift->startsAt ? $this->uncovered($shift->startsAt, $first, $leave) : [0, 0];
        [$early, $earlyCovered] = $last < $shift->endsAt ? $this->uncovered($last, $shift->endsAt, $leave) : [0, 0];

        return [
            'late_minutes' => $late > $grace ? $late : 0,
            'early_leave_minutes' => $early > $grace ? $early : 0,
            'overtime_minutes' => $this->overtime($shift, $last),
            'covered_by_leave_minutes' => $lateCovered + $earlyCovered,
        ];
    }

    /**
     * Whole minutes of [from, to) not covered by the leave ranges, and the covered minutes.
     *
     * @param  list<array{0: CarbonImmutable, 1: CarbonImmutable}>  $leave
     * @return array{0: int, 1: int}
     */
    private function uncovered(CarbonImmutable $from, CarbonImmutable $to, array $leave): array
    {
        $total = $this->minutes($from, $to);
        $covered = 0;

        foreach ($leave as [$leaveFrom, $leaveTo]) {
            $overlapFrom = $from->max($leaveFrom);
            $overlapTo = $to->min($leaveTo);

            if ($overlapTo > $overlapFrom) {
                $covered += $this->minutes($overlapFrom, $overlapTo);
            }
        }

        $covered = min($covered, $total);

        return [$total - $covered, $covered];
    }

    /** A6 + owner decision: minutes after the shift end count only above the threshold, then in full. */
    private function overtime(WorkingHours $shift, CarbonImmutable $last): int
    {
        $extra = $last > $shift->endsAt ? $this->minutes($shift->endsAt, $last) : 0;
        $threshold = $this->settings->get('attendance_overtime_threshold_minutes');

        return $extra > (is_int($threshold) ? $threshold : 15) ? $extra : 0;
    }

    /** The datetime of an HH:MM time within the shift starting on $day (night shifts wrap past midnight). */
    private function onShift(WorkingHours $shift, CarbonImmutable $day, string $time): CarbonImmutable
    {
        $at = $day->setTimeFromTimeString($time);

        return $shift->crossesMidnight && $at < $shift->startsAt ? $at->addDay() : $at;
    }

    private function isEmployed(Employee $employee, CarbonImmutable $day): bool
    {
        if ($day->lt($employee->hire_date)) {
            return false;
        }

        return $employee->terminated_at === null || ! $day->gt($employee->terminated_at);
    }

    private function graceMinutes(): int
    {
        $grace = $this->settings->get('attendance_grace_minutes');

        return is_int($grace) ? $grace : 10;
    }

    /** Whole minutes (seconds dropped). */
    private function minutes(CarbonImmutable $from, CarbonImmutable $to): int
    {
        return intdiv($to->getTimestamp() - $from->getTimestamp(), 60);
    }
}
