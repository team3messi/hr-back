<?php

declare(strict_types=1);

namespace Modules\Calendar\Services;

use Carbon\CarbonImmutable;
use Modules\Calendar\Models\ScheduleOverride;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Models\Employee;
use Modules\Organization\Models\Department;

/**
 * H-32 / H-33: does a change to a schedule override rewrite hours already worked? Shared by saving and deleting.
 * "Started" is judged on the BASE (assigned) schedule, ignoring every override (the one being changed and any other one
 * for today), so an applied late-start override can never hide a start that already happened.
 */
final readonly class OverrideWorkdayStart
{
    public function __construct(private WorkCalendar $calendar) {}

    /** The stored override covers a past date, or today after any of its targets' workday started. */
    public function touchesWorkedHours(ScheduleOverride $override): bool
    {
        $today = CarbonImmutable::today();

        if ($override->starts_on->lessThan($today)) {
            return true;
        }

        if ($override->starts_on->greaterThan($today) || $override->ends_on->lessThan($today)) {
            return false;
        }

        $targets = $override->targets()->get(['department_id', 'employee_id']);

        return $this->anyWorkdayStarted(
            $override->applies_to_everyone,
            array_values(array_filter($targets->pluck('department_id')->all(), is_string(...))),
            array_values(array_filter($targets->pluck('employee_id')->all(), is_string(...))),
        );
    }

    /**
     * Has the workday of ANY of these targets already started today (base scheduled start ≤ now)? All off → false.
     *
     * @param  list<string>  $departmentIds
     * @param  list<string>  $employeeIds
     */
    public function anyWorkdayStarted(bool $everyone, array $departmentIds, array $employeeIds): bool
    {
        $now = CarbonImmutable::now();

        if (! $this->calendar->isWorkingDay($now)) {
            return false;
        }

        $targets = Employee::query()->where('status', EmployeeStatus::Active)
            ->when(! $everyone, fn ($q) => $q->where(fn ($t) => $t
                ->whereIn('id', $employeeIds)
                ->orWhereIn('department_id', $departmentIds === [] ? [] : Department::subtreeIdsOf($departmentIds))))
            ->get();

        foreach ($targets as $employee) {
            $base = $this->calendar->assignedScheduleFor($employee, $now);
            $hours = $base === null ? null : $this->calendar->hoursOf($base, $now);

            if ($hours !== null && $hours->startsAt->lessThanOrEqualTo($now)) {
                return true;
            }
        }

        return false;
    }
}
