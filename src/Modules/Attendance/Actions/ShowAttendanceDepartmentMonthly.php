<?php

declare(strict_types=1);

namespace Modules\Attendance\Actions;

use Modules\Attendance\Contracts\EmployeeMonthTotals;
use Modules\Attendance\Contracts\MonthlyTotals;
use Modules\Employees\Enums\EmploymentType;
use Modules\Employees\Models\Employee;
use Modules\Organization\Models\Department;

/** A department subtree's monthly attendance totals (T3): per employee, plus the department total. */
final readonly class ShowAttendanceDepartmentMonthly
{
    public function __construct(private MonthlyTotals $totals) {}

    /** @return array{employees: list<EmployeeMonthTotals>, total: EmployeeMonthTotals} */
    public function handle(Department $department, int $year, int $month, ?EmploymentType $employmentType = null): array
    {
        $rows = $this->totals->forDepartment($department, $year, $month);

        // Phase 11 E1: narrow to one employment type (inside the department scope; the total follows the filter).
        if ($employmentType !== null) {
            $kept = Employee::withTrashed()->whereIn('id', array_map(fn (EmployeeMonthTotals $row): string => $row->employeeId, $rows))
                ->where('employment_type', $employmentType)->pluck('id')->all();
            $rows = array_values(array_filter($rows, fn (EmployeeMonthTotals $row): bool => in_array($row->employeeId, $kept, true)));
        }

        $sum = fn (string $field): int => array_sum(array_map(fn (EmployeeMonthTotals $row): int => $row->{$field}, $rows));

        return [
            'employees' => $rows,
            'total' => new EmployeeMonthTotals(
                employeeId: '',
                year: $year,
                month: $month,
                presentDays: $sum('presentDays'),
                incompleteDays: $sum('incompleteDays'),
                unexcusedAbsentDays: $sum('unexcusedAbsentDays'),
                excusedAbsentDays: $sum('excusedAbsentDays'),
                onLeaveDays: $sum('onLeaveDays'),
                workedMinutes: $sum('workedMinutes'),
                lateMinutes: $sum('lateMinutes'),
                earlyLeaveMinutes: $sum('earlyLeaveMinutes'),
                overtimeMinutes: $sum('overtimeMinutes'),
                coveredByLeaveMinutes: $sum('coveredByLeaveMinutes'),
                lateDays: $sum('lateDays'),
                earlyLeaveDays: $sum('earlyLeaveDays'),
            ),
        ];
    }
}
