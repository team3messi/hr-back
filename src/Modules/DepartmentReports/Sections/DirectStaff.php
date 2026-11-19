<?php

declare(strict_types=1);

namespace Modules\DepartmentReports\Sections;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Models\Employee;
use Modules\Organization\Models\Department;

/** The department's DIRECT staff for a month (M7): active members, plus members who left during that month. */
final class DirectStaff
{
    /** @return Collection<int, Employee> ordered by employee number */
    public static function of(Department $department, int $year, int $month): Collection
    {
        $first = CarbonImmutable::parse(sprintf('%04d-%02d-01', $year, $month));

        return Employee::query()
            ->where('department_id', $department->id)
            ->where(fn ($q) => $q->where('status', EmployeeStatus::Active)->orWhereDate('terminated_at', '>=', $first->toDateString()))
            ->whereDate('hire_date', '<=', $first->endOfMonth()->toDateString())
            ->orderBy('employee_number')
            ->get();
    }
}
