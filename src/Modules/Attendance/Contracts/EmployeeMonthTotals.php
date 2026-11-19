<?php

declare(strict_types=1);

namespace Modules\Attendance\Contracts;

/**
 * One employee's attendance totals for one calendar month (see MonthlyTotals). Day counts are numbers of
 * attendance_days rows by status; minute totals are sums over the month's rows.
 */
final readonly class EmployeeMonthTotals
{
    public function __construct(
        public string $employeeId,
        public int $year,
        public int $month,
        /** Days with status present or incomplete (incomplete = present, hours unknown, T4). */
        public int $presentDays,
        /** Days with status incomplete (one punch only). */
        public int $incompleteDays,
        /** Days with status absent and is_excused = false (T2). */
        public int $unexcusedAbsentDays,
        /** Days with status absent and is_excused = true (covered by leave or an approved correction). */
        public int $excusedAbsentDays,
        /** Days with status on_leave. */
        public int $onLeaveDays,
        /** Sum of worked_minutes (null rows count as 0). */
        public int $workedMinutes,
        public int $lateMinutes,
        public int $earlyLeaveMinutes,
        public int $overtimeMinutes,
        public int $coveredByLeaveMinutes,
        /** Days with late_minutes > 0. */
        public int $lateDays,
        /** Days with early_leave_minutes > 0. */
        public int $earlyLeaveDays,
    ) {}

    /** Late + early-leave minutes: the figure compared with the T3 warning threshold. */
    public function latenessMinutes(): int
    {
        return $this->lateMinutes + $this->earlyLeaveMinutes;
    }
}
