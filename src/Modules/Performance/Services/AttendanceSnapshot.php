<?php

declare(strict_types=1);

namespace Modules\Performance\Services;

use Modules\Attendance\Contracts\EmployeeMonthTotals;

/** The month's attendance shown next to an evaluation (§10): live before submission, frozen on the form at submission. */
final class AttendanceSnapshot
{
    /** @return array<string, int> */
    public static function from(EmployeeMonthTotals $totals): array
    {
        return [
            'present_days' => $totals->presentDays,
            'incomplete_days' => $totals->incompleteDays,
            'unexcused_absent_days' => $totals->unexcusedAbsentDays,
            'excused_absent_days' => $totals->excusedAbsentDays,
            'on_leave_days' => $totals->onLeaveDays,
            'late_days' => $totals->lateDays,
            'late_minutes' => $totals->lateMinutes,
            'early_leave_days' => $totals->earlyLeaveDays,
            'early_leave_minutes' => $totals->earlyLeaveMinutes,
            'overtime_minutes' => $totals->overtimeMinutes,
            'worked_minutes' => $totals->workedMinutes,
        ];
    }
}
