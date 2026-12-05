<?php

declare(strict_types=1);

namespace Modules\DepartmentReports\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Modules\Attendance\Contracts\MonthlyTotals;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Leave\Enums\LeaveRequestStatus;
use Modules\Leave\Models\LeaveRequestDay;
use Modules\Letters\Enums\ThankYouStatus;
use Modules\Letters\Enums\WarningDecision;
use Modules\Letters\Enums\WarningStatus;
use Modules\Letters\Models\ThankYouLetter;
use Modules\Letters\Models\Warning;
use Modules\Letters\Policies\LetterAccess;
use Modules\Organization\Models\Department;

/**
 * V57: an on-demand report of ONE employee or ONE team (a department and its subtree) over any span of days (a
 * week, a month, or dates the reader picks), compiled only from data already in the system: nobody writes or
 * submits it. Per employee: attendance totals, approved leave days and issued thank-you letters; warnings only for
 * the warnings staff (managers never see warnings). The request checks the reader's scope.
 */
final readonly class BuildPeriodReport
{
    /** The numeric columns, in report order (the totals row sums them). */
    public const array NUMBERS = [
        'present_days', 'incomplete_days', 'unexcused_absent_days', 'excused_absent_days', 'on_leave_days',
        'late_days', 'late_minutes', 'early_leave_days', 'early_leave_minutes', 'overtime_minutes', 'worked_minutes',
        'leave_days', 'thank_you_letters', 'warnings',
    ];

    public function __construct(private MonthlyTotals $attendance, private LetterAccess $letters) {}

    /**
     * @return array{
     *     from: string, to: string, days: int,
     *     subject: array{type: string, id: string, name: string|null, employee_number: string|null},
     *     includes_warnings: bool,
     *     employees: list<array{employee_id: string, employee_number: string|null, name: string|null, department: string|null, present_days: int, incomplete_days: int, unexcused_absent_days: int, excused_absent_days: int, on_leave_days: int, late_days: int, late_minutes: int, early_leave_days: int, early_leave_minutes: int, overtime_minutes: int, worked_minutes: int, leave_days: float, thank_you_letters: int, warnings?: int}>,
     *     totals: array<string, float|int>
     * }
     */
    public function handle(User $viewer, Employee|Department $subject, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $employees = $this->employees($subject, $from, $to);
        $ids = array_values(array_filter($employees->pluck('id')->all(), 'is_string'));
        $withWarnings = $this->letters->isWarningStaff($viewer);

        $attendance = $this->attendance->forPeriod($ids, $from, $to);
        $leave = $this->leaveDays($ids, $from, $to);
        $thanks = $this->count(ThankYouLetter::query()->where('status', ThankYouStatus::Issued), 'issued_at', $ids, $from, $to);
        $warnings = $withWarnings
            ? $this->count(Warning::query()->where('status', WarningStatus::Informed)->where('decision', WarningDecision::Approved), 'informed_at', $ids, $from, $to)
            : [];

        $rows = array_values($employees->map(function (Employee $employee) use ($attendance, $leave, $thanks, $warnings, $withWarnings): array {
            $t = $attendance[$employee->id] ?? null;

            $row = [
                'employee_id' => $employee->id,
                'employee_number' => $employee->employee_number,
                'name' => $employee->full_name_ar,
                'department' => $employee->department->name,
                'present_days' => $t->presentDays ?? 0,
                'incomplete_days' => $t->incompleteDays ?? 0,
                'unexcused_absent_days' => $t->unexcusedAbsentDays ?? 0,
                'excused_absent_days' => $t->excusedAbsentDays ?? 0,
                'on_leave_days' => $t->onLeaveDays ?? 0,
                'late_days' => $t->lateDays ?? 0,
                'late_minutes' => $t->lateMinutes ?? 0,
                'early_leave_days' => $t->earlyLeaveDays ?? 0,
                'early_leave_minutes' => $t->earlyLeaveMinutes ?? 0,
                'overtime_minutes' => $t->overtimeMinutes ?? 0,
                'worked_minutes' => $t->workedMinutes ?? 0,
                'leave_days' => round($leave[$employee->id] ?? 0.0, 2),
                'thank_you_letters' => $thanks[$employee->id] ?? 0,
            ];

            if ($withWarnings) {
                $row['warnings'] = $warnings[$employee->id] ?? 0;
            }

            return $row;
        })->all());

        $totals = [];

        foreach (self::NUMBERS as $column) {
            if ($column !== 'warnings' || $withWarnings) {
                $totals[$column] = round(array_sum(array_column($rows, $column)), 2);
            }
        }

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'days' => (int) $from->diffInDays($to) + 1,
            'subject' => $subject instanceof Employee
                ? ['type' => 'employee', 'id' => $subject->id, 'name' => $subject->full_name_ar, 'employee_number' => $subject->employee_number]
                : ['type' => 'department', 'id' => $subject->id, 'name' => $subject->name, 'employee_number' => null],
            'includes_warnings' => $withWarnings,
            'employees' => $rows,
            'totals' => $totals,
        ];
    }

    /**
     * The team's members over the span (subtree, active or left during it, hired by its end); one employee alone.
     *
     * @return Collection<int, Employee>
     */
    private function employees(Employee|Department $subject, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        if ($subject instanceof Employee) {
            return new Collection([$subject->loadMissing('department')]);
        }

        return Employee::query()
            ->with('department')
            ->whereIn('department_id', $subject->subtreeIds())
            ->where(fn (Builder $q) => $q->where('status', EmployeeStatus::Active)->orWhereDate('terminated_at', '>=', $from->toDateString()))
            ->where(fn (Builder $q) => $q->whereNull('hire_date')->orWhereDate('hire_date', '<=', $to->toDateString()))
            ->orderBy('employee_number')
            ->get();
    }

    /**
     * Approved / completed leave taken in the span (active days), in days.
     *
     * @param  list<string>  $ids
     * @return array<string, float>
     */
    private function leaveDays(array $ids, CarbonImmutable $from, CarbonImmutable $to): array
    {
        if ($ids === []) {
            return [];
        }

        $out = [];
        $rows = LeaveRequestDay::query()->toBase()
            ->whereIn('employee_id', $ids)
            ->where('is_active', true)
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('leave_requests')
                ->whereColumn('leave_requests.id', 'leave_request_days.leave_request_id')
                ->whereIn('leave_requests.status', [LeaveRequestStatus::Approved->value, LeaveRequestStatus::Completed->value]))
            ->groupBy('employee_id')
            ->select('employee_id')
            ->selectRaw('coalesce(sum(amount), 0) as days')
            ->get();

        foreach ($rows as $row) {
            if (is_string($row->employee_id) && is_numeric($row->days)) {
                $out[$row->employee_id] = (float) $row->days;
            }
        }

        return $out;
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @param  list<string>  $ids
     * @return array<string, int>
     */
    private function count(Builder $query, string $column, array $ids, CarbonImmutable $from, CarbonImmutable $to): array
    {
        if ($ids === []) {
            return [];
        }

        $out = [];
        $rows = $query->toBase()
            ->whereIn('employee_id', $ids)
            ->where($column, '>=', $from->startOfDay())
            ->where($column, '<', $to->addDay()->startOfDay())
            ->groupBy('employee_id')
            ->select('employee_id')
            ->selectRaw('count(*) as total')
            ->get();

        foreach ($rows as $row) {
            if (is_string($row->employee_id) && is_numeric($row->total)) {
                $out[$row->employee_id] = (int) $row->total;
            }
        }

        return $out;
    }
}
