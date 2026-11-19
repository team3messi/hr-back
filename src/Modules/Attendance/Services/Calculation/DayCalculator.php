<?php

declare(strict_types=1);

namespace Modules\Attendance\Services\Calculation;

use Carbon\CarbonImmutable;
use Modules\Attendance\Enums\DayStatus;
use Modules\Attendance\Models\AttendanceDay;
use Modules\Attendance\Models\AttendancePunch;
use Modules\Calendar\Services\ResolvedSchedule;
use Modules\Calendar\Services\WorkCalendar;
use Modules\Calendar\Services\WorkingHours;
use Modules\Employees\Models\Employee;
use Modules\Leave\Enums\DayPart;
use Modules\Shared\Services\Settings;

/**
 * Computes ONE attendance_days row for an employee and a date (T9), from WorkCalendar, approved leave and the
 * valid (non-voided) punches attributed to the date (PunchWindow: first punch = in, last = out, A4).
 *
 * Status, in order: outside employment → no row (deleted); weekend; holiday; no working hours → not_scheduled;
 * approved full-day leave → on_leave; otherwise 0 punches → absent (unexcused), 1 → incomplete (present, hours
 * unknown, T4), 2+ → present.
 *
 * Working days:
 *  - expected hours = the shift, or its other half when a half day of leave is approved (first_half = start to
 *    midpoint, second_half = midpoint to end);
 *  - late = minutes from the expected start to the first punch, early leave = from the last punch to the expected
 *    end, each minus the minutes covered by approved hourly leave (covered_by_leave_minutes), and counted in full
 *    (from the start / to the end) only when above the grace (setting attendance_grace_minutes, A4);
 *  - overtime = minutes after the shift end, counted in full only above attendance_overtime_threshold_minutes
 *    (15; A6, recorded only); worked = last − first punch (no break deduction).
 * Weekend, holiday and not-scheduled days with 2+ punches: all worked minutes are overtime (no threshold).
 */
final readonly class DayCalculator
{
    public function __construct(
        private WorkCalendar $calendar,
        private PunchWindow $window,
        private Settings $settings,
    ) {}

    /** Recomputes and stores the day (idempotent). Returns null when the date is outside the employment. */
    public function calculate(Employee $employee, CarbonImmutable $date): ?AttendanceDay
    {
        $day = $date->startOfDay();

        if (! $this->isEmployed($employee, $day)) {
            AttendanceDay::query()->where('employee_id', $employee->id)->whereDate('date', $day->toDateString())->delete();

            return null;
        }

        return AttendanceDay::query()->updateOrCreate(
            ['employee_id' => $employee->id, 'date' => $day->toDateString()],
            [...$this->compute($employee, $day), 'computed_at' => now()],
        );
    }

    /** @return array<string, mixed> the computed attendance_days columns (without computed_at) */
    public function compute(Employee $employee, CarbonImmutable $day): array
    {
        [$from, $to] = $this->window->for($employee, $day);
        $punches = AttendancePunch::query()
            ->valid()
            ->where('employee_id', $employee->id)
            ->where('punched_at', '>=', $from)
            ->where('punched_at', '<', $to)
            ->orderBy('punched_at')
            ->pluck('punched_at')
            ->map(fn ($at): CarbonImmutable => CarbonImmutable::instance($at))
            ->values()
            ->all();
        $first = $punches[0] ?? null;
        $last = count($punches) >= 2 ? $punches[count($punches) - 1] : null;

        $resolved = $this->calendar->scheduleFor($employee, $day);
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
            $this->calendar->isWeekend($day) => DayStatus::Weekend,
            $this->calendar->isHoliday($day) => DayStatus::Holiday,
            default => null,
        };
        $hours = $offDay === null ? $this->calendar->hoursFor($employee, $day) : null;

        if (! $hours instanceof WorkingHours) {
            return [...$row, 'status' => $offDay ?? DayStatus::NotScheduled, 'overtime_minutes' => $row['worked_minutes'] ?? 0];
        }

        $leave = LeaveOnDay::for($employee, $day);

        if ($leave->fullDay) {
            return [...$row, 'status' => DayStatus::OnLeave, 'scheduled_start' => $hours->startsAt, 'scheduled_end' => $hours->endsAt];
        }

        [$start, $end] = $this->expectedHours($hours, $leave->half);
        $row = [...$row, 'scheduled_start' => $start, 'scheduled_end' => $end];

        if ($first === null) {
            return [...$row, 'status' => DayStatus::Absent];
        }

        if ($last === null) {
            return [...$row, 'status' => DayStatus::Incomplete];
        }

        return [...$row, ...$this->timing($first, $last, $start, $end, $hours, $leave->hourly, $day)];
    }

    /**
     * @param  list<array{0: string, 1: string}>  $hourlyLeave
     * @return array{late_minutes: int, early_leave_minutes: int, overtime_minutes: int, covered_by_leave_minutes: int}
     */
    private function timing(CarbonImmutable $first, CarbonImmutable $last, CarbonImmutable $start, CarbonImmutable $end, WorkingHours $shift, array $hourlyLeave, CarbonImmutable $day): array
    {
        $grace = $this->graceMinutes();
        $leave = array_map(fn (array $range): array => [$this->onShift($shift, $day, $range[0]), $this->onShift($shift, $day, $range[1])], $hourlyLeave);

        [$late, $lateCovered] = $first > $start ? $this->uncovered($start, $first, $leave) : [0, 0];
        [$early, $earlyCovered] = $last < $end ? $this->uncovered($last, $end, $leave) : [0, 0];

        return [
            'late_minutes' => $late > $grace ? $late : 0,
            'early_leave_minutes' => $early > $grace ? $early : 0,
            'overtime_minutes' => $this->overtime($shift, $last),
            'covered_by_leave_minutes' => $lateCovered + $earlyCovered,
        ];
    }

    /**
     * Minutes of [from, to) not covered by the leave ranges, and the covered minutes.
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

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} the hours the employee is expected to work */
    private function expectedHours(WorkingHours $hours, ?DayPart $halfOnLeave): array
    {
        $midpoint = $hours->startsAt->addMinutes(intdiv($this->minutes($hours->startsAt, $hours->endsAt), 2));

        return match ($halfOnLeave) {
            DayPart::FirstHalf => [$midpoint, $hours->endsAt],
            DayPart::SecondHalf => [$hours->startsAt, $midpoint],
            default => [$hours->startsAt, $hours->endsAt],
        };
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

    /** A6 + owner decision: minutes after the shift end count only above the threshold, then in full. */
    private function overtime(WorkingHours $shift, CarbonImmutable $last): int
    {
        $extra = $last > $shift->endsAt ? $this->minutes($shift->endsAt, $last) : 0;
        $threshold = $this->settings->get('attendance_overtime_threshold_minutes');

        return $extra > (is_int($threshold) ? $threshold : 15) ? $extra : 0;
    }

    private function graceMinutes(): int
    {
        $grace = $this->settings->get('attendance_grace_minutes');

        return is_int($grace) ? $grace : 10;
    }

    private function minutes(CarbonImmutable $from, CarbonImmutable $to): int
    {
        return intdiv($to->getTimestamp() - $from->getTimestamp(), 60);
    }
}
