<?php

declare(strict_types=1);

namespace Modules\Attendance\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use Modules\Calendar\Services\WorkCalendar;
use Modules\Calendar\Services\WorkingHours;
use Modules\Employees\Models\Employee;
use Modules\Leave\Enums\DayPart;
use Modules\Leave\Enums\LeaveRequestStatus;
use Modules\Leave\Models\LeaveRequestDay;
use Modules\Shared\Services\Settings;

/**
 * The business rules of a fingerprint correction at submission (T7, A5, Q1–Q4), returning the requested
 * check-in / check-out as date-times:
 *  - the employee is active;
 *  - the date is not in the future and its deadline has not passed: until the end of the Nth working day after it
 *    (setting attendance_correction_window_working_days, default 3);
 *  - the date is a scheduled working day (WorkCalendar::hoursFor);
 *  - "next day" check-out only for a shift crossing midnight; check-out after check-in; neither in the future;
 *    each within 4 hours of the scheduled hours (typo guard);
 *  - no overlap with APPROVED leave: full day, the half of a half day, or the interval of hourly leave.
 */
final readonly class CheckCorrectionRequest
{
    /** Requested times must lie within this many hours around the scheduled hours. */
    public const int TOLERANCE_HOURS = 4;

    public function __construct(
        private WorkCalendar $calendar,
        private Settings $settings,
    ) {}

    /** @return array{in: CarbonImmutable|null, out: CarbonImmutable|null} */
    public function handle(Employee $employee, CarbonImmutable $date, ?string $in, ?string $out, bool $outNextDay): array
    {
        if (! $employee->isActive()) {
            throw ValidationException::withMessages(['employee_id' => __('attendance_corrections.employee_inactive')]);
        }

        $date = $date->startOfDay();

        if ($date->isAfter(CarbonImmutable::today())) {
            throw ValidationException::withMessages(['date' => __('attendance_corrections.date_in_future')]);
        }

        $deadline = $this->deadline($date);

        if (CarbonImmutable::today()->isAfter($deadline)) {
            throw ValidationException::withMessages(['date' => __('attendance_corrections.window_passed', ['deadline' => $deadline->toDateString()])]);
        }

        $hours = $this->calendar->hoursFor($employee, $date);

        if (! $hours instanceof WorkingHours) {
            throw ValidationException::withMessages(['date' => __('attendance_corrections.not_scheduled')]);
        }

        if ($outNextDay && ! $hours->crossesMidnight) {
            throw ValidationException::withMessages(['requested_out_next_day' => __('attendance_corrections.next_day_not_night_shift')]);
        }

        $inAt = $in === null ? null : $date->setTimeFromTimeString($in);
        $outAt = $out === null ? null : ($outNextDay ? $date->addDay() : $date)->setTimeFromTimeString($out);

        if ($inAt !== null && $outAt !== null && ! $outAt->isAfter($inAt)) {
            throw ValidationException::withMessages(['requested_out' => __('attendance_corrections.out_before_in')]);
        }

        foreach (['requested_in' => $inAt, 'requested_out' => $outAt] as $field => $at) {
            if ($at === null) {
                continue;
            }

            if ($at->isFuture()) {
                throw ValidationException::withMessages([$field => __('attendance_corrections.time_in_future')]);
            }

            if ($at->isBefore($hours->startsAt->subHours(self::TOLERANCE_HOURS)) || $at->isAfter($hours->endsAt->addHours(self::TOLERANCE_HOURS))) {
                throw ValidationException::withMessages([$field => __('attendance_corrections.outside_shift', ['hours' => self::TOLERANCE_HOURS])]);
            }
        }

        $this->assertNoApprovedLeave($employee, $date, $hours, array_values(array_filter([$inAt, $outAt])));

        return ['in' => $inAt, 'out' => $outAt];
    }

    /** The last day a correction for $date may be submitted (end of the Nth working day after it). */
    public function deadline(CarbonImmutable $date): CarbonImmutable
    {
        $days = $this->settings->get('attendance_correction_window_working_days');

        return $this->calendar->addWorkingDays($date, is_int($days) ? $days : 3);
    }

    /** @param  list<CarbonImmutable>  $times */
    private function assertNoApprovedLeave(Employee $employee, CarbonImmutable $date, WorkingHours $hours, array $times): void
    {
        $leaveDays = LeaveRequestDay::query()
            ->where('employee_id', $employee->id)
            ->whereDate('date', $date->toDateString())
            ->where('is_active', true)
            ->whereHas('request', fn ($query) => $query->whereIn('status', [LeaveRequestStatus::Approved, LeaveRequestStatus::Completed]))
            ->with('request')
            ->get();

        $middle = $hours->startsAt->addMinutes(intdiv($hours->durationInMinutes(), 2));

        foreach ($leaveDays as $leaveDay) {
            [$from, $to] = match ($leaveDay->part) {
                DayPart::Full => [$hours->startsAt->subDay(), $hours->endsAt->addDay()],
                DayPart::FirstHalf => [$hours->startsAt, $middle],
                DayPart::SecondHalf => [$middle, $hours->endsAt],
                DayPart::Hours => [
                    $date->setTimeFromTimeString($leaveDay->request->starts_at ?? '00:00'),
                    $date->setTimeFromTimeString($leaveDay->request->ends_at ?? '00:00'),
                ],
            };

            foreach ($times as $time) {
                if ($leaveDay->part === DayPart::Full || ($time->greaterThanOrEqualTo($from) && $time->lessThanOrEqualTo($to))) {
                    throw ValidationException::withMessages(['date' => __('attendance_corrections.leave_overlap')]);
                }
            }
        }
    }
}
