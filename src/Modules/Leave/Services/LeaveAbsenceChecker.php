<?php

declare(strict_types=1);

namespace Modules\Leave\Services;

use Carbon\CarbonInterface;
use Modules\Employees\Models\Employee;
use Modules\Leave\Enums\DayPart;
use Modules\Leave\Enums\LeaveRequestStatus;
use Modules\Leave\Models\LeaveRequestDay;
use Modules\Workflow\Contracts\AbsenceChecker;

/**
 * R19 / E9: a manager is absent on a date when they have approved (or completed) full or half-day leave on it.
 * Hourly leave does not count.
 */
final class LeaveAbsenceChecker implements AbsenceChecker
{
    public function isAbsentOn(Employee $employee, CarbonInterface $date): bool
    {
        return LeaveRequestDay::query()
            ->where('employee_id', $employee->id)
            ->whereDate('date', $date->format('Y-m-d'))
            ->where('is_active', true)
            ->where('part', '!=', DayPart::Hours)
            ->whereHas('request', fn ($query) => $query->whereIn('status', [LeaveRequestStatus::Approved, LeaveRequestStatus::Completed]))
            ->exists();
    }
}
