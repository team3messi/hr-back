<?php

declare(strict_types=1);

namespace Modules\Leave\Services;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Modules\Calendar\Services\ResolvedSchedule;
use Modules\Calendar\Services\WorkCalendar;
use Modules\Employees\Enums\EmploymentType;
use Modules\Employees\Models\Employee;
use Modules\Employees\Models\EmployeeJobHistory;
use Modules\Leave\Models\EmployeeLeaveEntitlement;
use Modules\Leave\Models\LeaveEntitlementDefault;
use Modules\Leave\Models\LeaveType;

/**
 * Who may use a leave type and how much they get (R4, D8, I2–I4).
 *
 * - Employment type of a date: from the job history (I4), e.g. a trainee converted to permanent in
 *   July is a trainee January–June.
 * - Eligibility (I2): explicit per employment type (leave_entitlement_defaults.is_eligible; a missing
 *   row counts as eligible), plus the type's gender rule. Overrides change the amount, not eligibility.
 * - Amount: an override in effect on the 1st of the month wins and is final (never pro-rated); otherwise
 *   the default for the employment type of that 1st (null = 0), × the schedule ratio (I3): the
 *   employee's assigned weekly minutes ÷ the company schedule's, capped at 1, for every employment
 *   type. Not eligible that month = 0. Minute amounts are floored to the type's step (15 minutes).
 */
final readonly class EntitlementResolver
{
    public function __construct(private WorkCalendar $calendar) {}

    /** The entitlement for the month containing $date (eligibility, type and ratio taken on that month's 1st). */
    public function amountFor(Employee $employee, LeaveType $type, CarbonInterface $date): float
    {
        $firstOfMonth = CarbonImmutable::parse($date->format('Y-m-01'));

        if (! $this->isEligible($employee, $type, $firstOfMonth)) {
            return 0.0;
        }

        $override = $this->overrideOn($employee, $type, $firstOfMonth);

        if ($override instanceof EmployeeLeaveEntitlement) {
            return $this->stepped($type, $override->amount);
        }

        $amount = $this->defaultFor($type, $this->employmentTypeOn($employee, $firstOfMonth))?->amount;
        $amount ??= 0.0;

        return $this->stepped($type, $amount * $this->scheduleRatio($employee, $firstOfMonth));
    }

    /** Whether the employee may use the type on the date: employment type of that date (I2) and gender. */
    public function isEligible(Employee $employee, LeaveType $type, CarbonInterface $date): bool
    {
        return $this->ineligibilityReason($employee, $type, $date) === null;
    }

    /** 422 on `leave_type_id` when the employee may not use the type on the date. */
    public function assertEligible(Employee $employee, LeaveType $type, CarbonInterface $date): void
    {
        $reason = $this->ineligibilityReason($employee, $type, $date);

        if ($reason !== null) {
            throw ValidationException::withMessages(['leave_type_id' => $reason]);
        }
    }

    /** The employment type in effect on the date, from the job history (I4). */
    public function employmentTypeOn(Employee $employee, CarbonInterface $date): EmploymentType
    {
        $day = $date->format('Y-m-d');

        $period = EmployeeJobHistory::query()
            ->where('employee_id', $employee->id)
            ->whereDate('started_on', '<=', $day)
            ->orderByDesc('started_on')
            ->first();

        // Before the first period (e.g. before the hire date): the first period's type.
        $period ??= EmployeeJobHistory::query()->where('employee_id', $employee->id)->orderBy('started_on')->first();

        return $period === null ? $employee->employment_type : $period->employment_type;
    }

    public function defaultFor(LeaveType $type, EmploymentType $employmentType): ?LeaveEntitlementDefault
    {
        return LeaveEntitlementDefault::query()
            ->where('leave_type_id', $type->id)
            ->where('employment_type', $employmentType->value)
            ->first();
    }

    /** The override in effect on the date (latest effective_from on or before it), if any. */
    public function overrideOn(Employee $employee, LeaveType $type, CarbonInterface $date): ?EmployeeLeaveEntitlement
    {
        return EmployeeLeaveEntitlement::query()
            ->where('employee_id', $employee->id)
            ->where('leave_type_id', $type->id)
            ->whereDate('effective_from', '<=', $date->format('Y-m-d'))
            ->orderByDesc('effective_from')
            ->first();
    }

    /**
     * Weekly minutes of the employee's assigned schedule (overrides ignored) ÷ the company schedule's, on
     * the date, capped at 1 (I3). A missing schedule or a company total of 0 gives 1 (logged).
     */
    public function scheduleRatio(Employee $employee, CarbonInterface $date): float
    {
        $assigned = $this->calendar->assignedScheduleFor($employee, $date);
        $company = $this->calendar->companyScheduleOn($date);

        if (! $assigned instanceof ResolvedSchedule || ! $company instanceof ResolvedSchedule) {
            return $this->ratioFallback($employee, $date);
        }

        $total = $this->calendar->weeklyMinutes($company->schedule, $date);

        if ($total === 0) {
            return $this->ratioFallback($employee, $date);
        }

        return min(1.0, $this->calendar->weeklyMinutes($assigned->schedule, $date) / $total);
    }

    private function ineligibilityReason(Employee $employee, LeaveType $type, CarbonInterface $date): ?string
    {
        if ($type->gender !== null && $type->gender !== $employee->gender) {
            return __('leave.gender_only', ['type' => $type->name]);
        }

        $employmentType = $this->employmentTypeOn($employee, $date);

        if ($this->defaultFor($type, $employmentType)?->is_eligible === false) {
            return __('leave.not_eligible', [
                'type' => $type->name,
                'employment_type' => $this->employeesOf($employmentType),
            ]);
        }

        return null;
    }

    /** "trainees" for a built-in type that still has its own name; else the type's name as HR wrote it (V52). */
    private function employeesOf(EmploymentType $type): string
    {
        $key = 'leave.employment_types.'.$type->value;

        return Lang::has($key) && $type->label('en') === __('labels.employment_type.'.$type->value, [], 'en')
            ? (string) __($key)
            : $type->label();
    }

    private function ratioFallback(Employee $employee, CarbonInterface $date): float
    {
        Log::warning('Leave pro-rating skipped: missing schedule or company schedule without hours.', [
            'employee_id' => $employee->id,
            'date' => $date->format('Y-m-d'),
        ]);

        return 1.0;
    }

    private function stepped(LeaveType $type, float $amount): float
    {
        if ($type->isHourly()) {
            $step = max(1, $type->step_minutes ?? 1);

            return (float) (intdiv((int) floor($amount + 1e-9), $step) * $step);
        }

        return $amount;
    }
}
