<?php

declare(strict_types=1);

namespace Modules\Attendance\Services\Calculation;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Modules\Attendance\Contracts\EmployeeMonthTotals;
use Modules\Attendance\Contracts\MonthlyTotals;
use Modules\Attendance\Enums\DayStatus;
use Modules\Attendance\Models\AttendanceDay;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Models\Employee;
use Modules\Organization\Models\Department;

/**
 * Monthly totals from the computed attendance_days (T3; the attendance views and the monthly evaluations). One aggregate
 * query per call: per employee, or for every employee of a department subtree.
 */
final class AttendanceMonthlyTotals implements MonthlyTotals
{
    public function forEmployee(Employee $employee, int $year, int $month): EmployeeMonthTotals
    {
        [$from, $to] = $this->range($year, $month);

        return $this->totals([$employee->id], $from, $to, $year, $month)[$employee->id] ?? $this->empty($employee->id, $year, $month);
    }

    public function forDepartment(Department $department, int $year, int $month): array
    {
        [$from, $to] = $this->range($year, $month);

        $ids = array_values(Employee::query()
            ->whereIn('department_id', Department::subtreeIdsOf([$department->id]))
            ->where(fn (Builder $q) => $q
                ->where('status', EmployeeStatus::Active)
                ->orWhereExists(fn ($days) => $days->selectRaw('1')->from('attendance_days')
                    ->whereColumn('attendance_days.employee_id', 'employees.id')
                    ->whereBetween('attendance_days.date', [$from, $to])))
            ->orderBy('employee_number')
            ->pluck('id')
            ->filter(fn (mixed $id): bool => is_string($id))
            ->all());

        $totals = $this->totals($ids, $from, $to, $year, $month);

        return array_map(fn (string $id): EmployeeMonthTotals => $totals[$id] ?? $this->empty($id, $year, $month), $ids);
    }

    public function forPeriod(array $employeeIds, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $year = (int) $from->format('Y');
        $month = (int) $from->format('n');
        $totals = $this->totals($employeeIds, $from->toDateString(), $to->toDateString(), $year, $month);
        $out = [];

        foreach ($employeeIds as $id) {
            $out[$id] = $totals[$id] ?? $this->empty($id, $year, $month);
        }

        return $out;
    }

    /**
     * @param  list<string>  $employeeIds
     * @return array<string, EmployeeMonthTotals>
     */
    private function totals(array $employeeIds, string $from, string $to, int $year, int $month): array
    {
        if ($employeeIds === []) {
            return [];
        }
        $present = [DayStatus::Present->value, DayStatus::Incomplete->value];

        $rows = AttendanceDay::query()
            ->toBase()
            ->whereIn('employee_id', $employeeIds)
            ->whereBetween('date', [$from, $to])
            ->groupBy('employee_id')
            ->select('employee_id')
            ->selectRaw('count(*) filter (where status in (?, ?)) as present_days', $present)
            ->selectRaw('count(*) filter (where status = ?) as incomplete_days', [DayStatus::Incomplete->value])
            ->selectRaw('count(*) filter (where status = ? and not is_excused) as unexcused_absent_days', [DayStatus::Absent->value])
            ->selectRaw('count(*) filter (where status = ? and is_excused) as excused_absent_days', [DayStatus::Absent->value])
            ->selectRaw('count(*) filter (where status = ?) as on_leave_days', [DayStatus::OnLeave->value])
            ->selectRaw('coalesce(sum(worked_minutes), 0) as worked_minutes')
            ->selectRaw('coalesce(sum(late_minutes), 0) as late_minutes')
            ->selectRaw('coalesce(sum(early_leave_minutes), 0) as early_leave_minutes')
            ->selectRaw('coalesce(sum(overtime_minutes), 0) as overtime_minutes')
            ->selectRaw('coalesce(sum(covered_by_leave_minutes), 0) as covered_by_leave_minutes')
            ->selectRaw('count(*) filter (where late_minutes > 0) as late_days')
            ->selectRaw('count(*) filter (where early_leave_minutes > 0) as early_leave_days')
            ->get();

        $totals = [];

        foreach ($rows as $row) {
            if (is_string($row->employee_id)) {
                $totals[$row->employee_id] = new EmployeeMonthTotals(
                    employeeId: $row->employee_id,
                    year: $year,
                    month: $month,
                    presentDays: $this->int($row->present_days),
                    incompleteDays: $this->int($row->incomplete_days),
                    unexcusedAbsentDays: $this->int($row->unexcused_absent_days),
                    excusedAbsentDays: $this->int($row->excused_absent_days),
                    onLeaveDays: $this->int($row->on_leave_days),
                    workedMinutes: $this->int($row->worked_minutes),
                    lateMinutes: $this->int($row->late_minutes),
                    earlyLeaveMinutes: $this->int($row->early_leave_minutes),
                    overtimeMinutes: $this->int($row->overtime_minutes),
                    coveredByLeaveMinutes: $this->int($row->covered_by_leave_minutes),
                    lateDays: $this->int($row->late_days),
                    earlyLeaveDays: $this->int($row->early_leave_days),
                );
            }
        }

        return $totals;
    }

    private function empty(string $employeeId, int $year, int $month): EmployeeMonthTotals
    {
        return new EmployeeMonthTotals($employeeId, $year, $month, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0);
    }

    /** @return array{0: string, 1: string} first and last day (Y-m-d) */
    private function range(int $year, int $month): array
    {
        $first = CarbonImmutable::parse(sprintf('%04d-%02d-01', $year, $month));

        return [$first->toDateString(), $first->endOfMonth()->toDateString()];
    }

    private function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
