<?php

declare(strict_types=1);

namespace Modules\Attendance\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Database\Query\Builder as QueryBuilder;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Modules\Attendance\Http\Requests\DepartmentDayRequest;
use Modules\Attendance\Models\AttendanceDay;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Enums\EmploymentType;
use Modules\Employees\Models\Employee;
use Modules\Organization\Models\Department;

/**
 * One day for a department and its whole subtree (Q9): the active employees, plus anyone with a computed day on
 * that date, each with their attendance_day (null when not computed yet). Ordered by employee number.
 */
final class ShowAttendanceDepartmentDay
{
    /** @return LengthAwarePaginator<int, Employee> employees with `attendanceDayOn` set (AttendanceDay|null) */
    public function handle(Department $department, CarbonImmutable $date, int $perPage, ?string $employeeId = null, ?EmploymentType $employmentType = null, ?string $status = null): LengthAwarePaginator
    {
        $departmentIds = $department->subtreeIds();
        $day = $date->toDateString();

        $employees = Employee::query()
            ->withTrashed()
            ->whereIn('department_id', $departmentIds)
            ->when($employeeId !== null, fn (Builder $query) => $query->whereKey($employeeId))
            ->when($employmentType !== null, fn (Builder $query) => $query->where('employment_type', $employmentType)) // inside the subtree only
            ->when($status !== null, fn (Builder $query) => $query->whereExists(fn ($exists) => self::matching($exists->from('attendance_days')
                ->whereColumn('attendance_days.employee_id', 'employees.id')
                ->whereDate('attendance_days.date', $day), $status)))
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $active) => $active->where('status', EmployeeStatus::Active)->whereNull('deleted_at'))
                ->orWhereExists(fn ($exists) => $exists->from('attendance_days')
                    ->whereColumn('attendance_days.employee_id', 'employees.id')
                    ->whereDate('attendance_days.date', $day)))
            ->orderBy('employee_number')
            ->paginate($perPage);

        $days = AttendanceDay::query()
            ->whereIn('employee_id', $employees->getCollection()->modelKeys())
            ->whereDate('date', $day)
            ->get()
            ->keyBy('employee_id');

        $employees->getCollection()->each(fn (Employee $employee) => $employee->setRelation('attendanceDayOn', $days->get($employee->id)));

        return $employees;
    }

    /**
     * F4: the range form. Same people (active, or with a computed day in the range), each with their computed days in
     * [from, to] (`attendanceDaysIn`, date order). Paginated by employee.
     *
     * @return LengthAwarePaginator<int, Employee>
     */
    public function range(Department $department, CarbonImmutable $from, CarbonImmutable $to, int $perPage, ?string $employeeId = null, ?EmploymentType $employmentType = null, ?string $status = null): LengthAwarePaginator
    {
        $start = $from->toDateString();
        $end = $to->toDateString();

        $employees = Employee::query()
            ->withTrashed()
            ->whereIn('department_id', $department->subtreeIds())
            ->when($employeeId !== null, fn (Builder $query) => $query->whereKey($employeeId))
            ->when($employmentType !== null, fn (Builder $query) => $query->where('employment_type', $employmentType)) // inside the subtree only
            ->when($status !== null, fn (Builder $query) => $query->whereExists(fn ($exists) => self::matching($exists->from('attendance_days')
                ->whereColumn('attendance_days.employee_id', 'employees.id')
                ->whereDate('attendance_days.date', '>=', $start)
                ->whereDate('attendance_days.date', '<=', $end), $status)))
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $active) => $active->where('status', EmployeeStatus::Active)->whereNull('deleted_at'))
                ->orWhereExists(fn ($exists) => $exists->from('attendance_days')
                    ->whereColumn('attendance_days.employee_id', 'employees.id')
                    ->whereDate('attendance_days.date', '>=', $start)
                    ->whereDate('attendance_days.date', '<=', $end)))
            ->orderBy('employee_number')
            ->paginate($perPage);

        $days = AttendanceDay::query()
            ->whereIn('employee_id', $employees->getCollection()->modelKeys())
            ->whereDate('date', '>=', $start)
            ->whereDate('date', '<=', $end)
            ->when($status !== null, fn ($query) => self::matching($query, $status))
            ->orderBy('date')
            ->get()
            ->groupBy('employee_id');

        $employees->getCollection()->each(fn (Employee $employee) => $employee->setRelation('attendanceDaysIn', $days->get($employee->id) ?? new Collection));

        return $employees;
    }

    /** Narrows attendance_days rows to a day status, or `late` (late minutes > 0); null = no narrowing. */
    private static function matching(QueryBuilder $query, ?string $status): void
    {
        match ($status) {
            null => null,
            DepartmentDayRequest::LATE => $query->where('late_minutes', '>', 0),
            default => $query->where('status', $status),
        };
    }
}
