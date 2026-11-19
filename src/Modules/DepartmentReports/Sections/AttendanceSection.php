<?php

declare(strict_types=1);

namespace Modules\DepartmentReports\Sections;

use Modules\Attendance\Contracts\MonthlyTotals;
use Modules\DepartmentReports\Contracts\ReportSection;
use Modules\Employees\Models\Employee;
use Modules\Organization\Models\Department;

/** Attendance, lateness and absence per direct staff member + department totals (Attendance MonthlyTotals). */
final readonly class AttendanceSection implements ReportSection
{
    private const array FIELDS = ['present_days', 'unexcused_absent_days', 'incomplete_days', 'on_leave_days', 'late_minutes', 'early_leave_minutes', 'overtime_minutes', 'worked_minutes'];

    public function __construct(private MonthlyTotals $totals) {}

    public function key(): string
    {
        return 'attendance';
    }

    public function compile(Department $department, int $year, int $month, string $cycleId): array
    {
        $rows = DirectStaff::of($department, $year, $month)->map(function (Employee $employee) use ($year, $month): array {
            $t = $this->totals->forEmployee($employee, $year, $month);

            return [
                'employee' => ['id' => $employee->id, 'employee_number' => $employee->employee_number, 'name_ar' => $employee->full_name_ar, 'name_en' => $employee->full_name_en],
                'present_days' => $t->presentDays,
                'unexcused_absent_days' => $t->unexcusedAbsentDays,
                'incomplete_days' => $t->incompleteDays,
                'on_leave_days' => $t->onLeaveDays,
                'late_minutes' => $t->lateMinutes,
                'early_leave_minutes' => $t->earlyLeaveMinutes,
                'overtime_minutes' => $t->overtimeMinutes,
                'worked_minutes' => $t->workedMinutes,
            ];
        })->values()->all();

        $totals = [];

        foreach (self::FIELDS as $field) {
            $totals[$field] = array_sum(array_column($rows, $field));
        }

        return ['employees' => $rows, 'totals' => $totals];
    }
}
