<?php

declare(strict_types=1);

namespace Modules\Leave\Services;

use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use Modules\Calendar\Services\WorkCalendar;
use Modules\Employees\Models\Employee;
use Modules\Leave\Enums\DayPart;
use Modules\Leave\Enums\LeaveCounting;
use Modules\Leave\Models\LeaveRequestDay;
use Modules\Leave\Models\LeaveType;

/**
 * Every rule a leave request must pass except the balance (shared by quote and submit). Throws a
 * ValidationException keyed by the request field on the first broken group:
 *  - type active, employee active, not before the hire date, eligible (I2: employment type, gender);
 *  - counting (DayCounter), fixed length (computed end date for calendar-day types when omitted),
 *    max days / min–max minutes per request;
 *  - timing (D7), skipped when $anyDate (leave.record_any_date): min_notice_working_days N → start on or
 *    after today + N working days; late_submission_working_days N → today at most N working days after
 *    the end; same_day_only → the date is today; start_after_today → starts after today;
 *  - overlaps with the employee's active leave: a full day blocks everything; the two halves of one date
 *    can coexist; hourly leave is blocked by any day leave and by overlapping hourly times.
 */
final readonly class LeaveRules
{
    public function __construct(
        private WorkCalendar $calendar,
        private EntitlementResolver $entitlements,
        private DayCounter $counter,
    ) {}

    public function check(Employee $employee, LeaveType $type, LeaveSpec $spec, bool $anyDate, ?string $ignoreRequestId = null): LeaveCount
    {
        if (! $type->is_active) {
            throw ValidationException::withMessages(['leave_type_id' => __('leave.type_inactive')]);
        }

        if (! $employee->isActive()) {
            throw ValidationException::withMessages(['employee_id' => __('leave.employee_inactive')]);
        }

        $start = $spec->startsOn->startOfDay();

        if ($start->lt($employee->hire_date)) {
            throw ValidationException::withMessages(['starts_on' => __('leave.before_hire_date', ['date' => $employee->hire_date->toDateString()])]);
        }

        $this->entitlements->assertEligible($employee, $type, $start);

        $end = $this->endDate($type, $spec);
        $count = $this->counter->count($employee, $type, $start, $end, $spec->part, $spec->startsAt, $spec->endsAt);

        $this->assertLimits($type, $count);

        if (! $anyDate) {
            $this->assertTiming($type, $start, $end);
        }

        $this->assertNoOverlap($employee, $count, $ignoreRequestId);

        return $count;
    }

    /** The end date: as sent, the start for single-date leave, or start + fixed − 1 for fixed calendar-day types. */
    public function endDate(LeaveType $type, LeaveSpec $spec): CarbonImmutable
    {
        if ($spec->endsOn !== null) {
            return $spec->endsOn->startOfDay();
        }

        if ($type->fixed_per_request !== null && $type->counting === LeaveCounting::CalendarDays) {
            return $spec->startsOn->startOfDay()->addDays((int) ceil($type->fixed_per_request) - 1);
        }

        return $spec->startsOn->startOfDay();
    }

    private function assertLimits(LeaveType $type, LeaveCount $count): void
    {
        $total = round($count->total, 2);

        if ($type->fixed_per_request !== null && $total !== round($type->fixed_per_request, 2)) {
            throw ValidationException::withMessages(['ends_on' => __('leave.fixed_length', ['days' => $this->number($type->fixed_per_request)])]);
        }

        if ($type->max_per_request !== null && $total > $type->max_per_request) {
            throw ValidationException::withMessages(['ends_on' => __('leave.too_long', ['days' => $this->number($type->max_per_request)])]);
        }

        if ($type->isHourly()) {
            if ($type->min_per_request_minutes !== null && $total < $type->min_per_request_minutes) {
                throw ValidationException::withMessages(['ends_at' => __('leave.minutes_too_short', ['minutes' => $type->min_per_request_minutes])]);
            }

            if ($type->max_per_request_minutes !== null && $total > $type->max_per_request_minutes) {
                throw ValidationException::withMessages(['ends_at' => __('leave.minutes_too_long', ['minutes' => $type->max_per_request_minutes])]);
            }
        }
    }

    private function assertTiming(LeaveType $type, CarbonImmutable $start, CarbonImmutable $end): void
    {
        $today = CarbonImmutable::today();

        if ($type->min_notice_working_days !== null) {
            $earliest = $type->min_notice_working_days === 0 ? $today : $this->calendar->addWorkingDays($today, $type->min_notice_working_days);

            if ($start->lt($earliest)) {
                throw ValidationException::withMessages(['starts_on' => __('leave.notice_required', [
                    'days' => $type->min_notice_working_days,
                    'date' => $earliest->toDateString(),
                ])]);
            }
        }

        if ($type->late_submission_working_days !== null) {
            $latest = $this->calendar->addWorkingDays($end, $type->late_submission_working_days);

            if ($today->gt($latest)) {
                throw ValidationException::withMessages(['ends_on' => __('leave.too_late', ['days' => $type->late_submission_working_days])]);
            }
        }

        if ($type->same_day_only && ! $start->equalTo($today)) {
            throw ValidationException::withMessages(['starts_on' => __('leave.same_day_only')]);
        }

        if ($type->start_after_today && ! $start->gt($today)) {
            throw ValidationException::withMessages(['starts_on' => __('leave.start_after_today')]);
        }
    }

    private function assertNoOverlap(Employee $employee, LeaveCount $count, ?string $ignoreRequestId): void
    {
        $byDate = [];

        foreach ($count->days as $day) {
            $byDate[$day->date->toDateString()] = $day;
        }

        $existing = LeaveRequestDay::query()
            ->with('request')
            ->where('employee_id', $employee->id)
            ->where('is_active', true)
            ->whereIn('date', array_keys($byDate))
            ->when($ignoreRequestId !== null, fn ($query) => $query->where('leave_request_id', '!=', $ignoreRequestId))
            ->get();

        foreach ($existing as $other) {
            $mine = $byDate[$other->date->toDateString()] ?? null;

            if ($mine instanceof CountedDay && $this->clashes($mine, $other, $count)) {
                throw ValidationException::withMessages(['starts_on' => __('leave.overlap', ['date' => $other->date->toDateString()])]);
            }
        }
    }

    private function clashes(CountedDay $mine, LeaveRequestDay $other, LeaveCount $count): bool
    {
        if ($mine->part === DayPart::Full || $other->part === DayPart::Full) {
            return true;
        }

        if ($mine->part === DayPart::Hours && $other->part === DayPart::Hours) {
            $otherStart = substr($other->request->starts_at ?? '', 0, 5);
            $otherEnd = substr($other->request->ends_at ?? '', 0, 5);
            $start = $count->startsAt?->format('H:i') ?? '';
            $end = $count->endsAt?->format('H:i') ?? '';

            return $start < $otherEnd && $otherStart < $end;
        }

        // Half day vs hourly leave, or the same half twice. The two halves of one date can coexist.
        return $mine->part === DayPart::Hours || $other->part === DayPart::Hours || $mine->part === $other->part;
    }

    private function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }
}
