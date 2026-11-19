<?php

declare(strict_types=1);

namespace Modules\Attendance\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Attendance\Contracts\EmployeeMonthTotals;

/**
 * Monthly attendance totals (T3).
 *
 * @property EmployeeMonthTotals $resource
 */
final class MonthTotalsResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $t = $this->resource;

        return [
            /** Null for a department total. */
            'employee_id' => $t->employeeId === '' ? null : $t->employeeId,
            'year' => $t->year,
            'month' => $t->month,
            /** Present days, incomplete ones included (present, hours unknown). */
            'present_days' => $t->presentDays,
            'incomplete_days' => $t->incompleteDays,
            'unexcused_absent_days' => $t->unexcusedAbsentDays,
            'excused_absent_days' => $t->excusedAbsentDays,
            'on_leave_days' => $t->onLeaveDays,
            'worked_minutes' => $t->workedMinutes,
            'late_minutes' => $t->lateMinutes,
            'early_leave_minutes' => $t->earlyLeaveMinutes,
            /** Late + early leave: compared with the warning threshold (T3). */
            'lateness_minutes' => $t->latenessMinutes(),
            'overtime_minutes' => $t->overtimeMinutes,
            'covered_by_leave_minutes' => $t->coveredByLeaveMinutes,
            'late_days' => $t->lateDays,
            'early_leave_days' => $t->earlyLeaveDays,
        ];
    }
}
