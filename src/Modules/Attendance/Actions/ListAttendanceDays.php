<?php

declare(strict_types=1);

namespace Modules\Attendance\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Modules\Attendance\Models\AttendanceDay;
use Modules\Employees\Models\Employee;

/** An employee's computed attendance days in a date range (both ends included), oldest first. */
final class ListAttendanceDays
{
    /** @return Collection<int, AttendanceDay> */
    public function handle(Employee $employee, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        return AttendanceDay::query()
            ->where('employee_id', $employee->id)
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->orderBy('date')
            ->get();
    }
}
