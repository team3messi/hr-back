<?php

declare(strict_types=1);

namespace Modules\Attendance\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Modules\Attendance\Actions\ListAttendanceDays;
use Modules\Attendance\Actions\ListAttendancePunches;
use Modules\Attendance\Actions\ShowAttendanceDepartmentDay;
use Modules\Attendance\Actions\ShowAttendanceDepartmentMonthly;
use Modules\Attendance\Actions\ShowAttendanceMonthly;
use Modules\Attendance\Http\Requests\AttendanceRangeRequest;
use Modules\Attendance\Http\Requests\DepartmentDayRequest;
use Modules\Attendance\Http\Requests\MonthlyAttendanceRequest;
use Modules\Attendance\Http\Resources\AttendanceDayResource;
use Modules\Attendance\Http\Resources\AttendancePunchResource;
use Modules\Attendance\Http\Resources\DepartmentDayRowResource;
use Modules\Attendance\Http\Resources\MonthTotalsResource;
use Modules\Employees\Models\Employee;
use Modules\Organization\Models\Department;

/**
 * Attendance views (T6): the employee (own), their department manager (subtree, automatic) and
 * `attendance.view_all` (hr, administration, ceo, deputy_ceo).
 *
 * @tags Attendance
 */
final class AttendanceController
{
    /**
     * An employee's attendance days.
     *
     * Computed days between `from` and `to` (max 93 days), oldest first. Dates not computed yet are absent.
     */
    public function days(AttendanceRangeRequest $request, Employee $employee, ListAttendanceDays $action): AnonymousResourceCollection
    {
        return AttendanceDayResource::collection($action->handle($employee, $request->from(), $request->to()));
    }

    /**
     * An employee's punches.
     *
     * Every punch between `from` 00:00 and the morning after `to` (night shifts), voided ones included
     * (`is_voided`, with who / when / why). Oldest first.
     */
    public function punches(AttendanceRangeRequest $request, Employee $employee, ListAttendancePunches $action): AnonymousResourceCollection
    {
        return AttendancePunchResource::collection($action->handle($employee, $request->from(), $request->to()));
    }

    /**
     * One day for a department.
     *
     * The department and its whole subtree: active employees (and anyone with a computed day on that date), each
     * with their day (null when not computed yet). Managers: departments they manage (subtree). Paginated.
     *
     * Range form (F4): `from` and `to` (at most 93 days, else 422) instead of `date`: each row carries `days` (the
     * computed days in the range) instead of `day`. `employee_id` narrows to one person of the subtree.
     */
    public function department(DepartmentDayRequest $request, ShowAttendanceDepartmentDay $action): AnonymousResourceCollection
    {
        $department = $request->department();
        abort_unless($department instanceof Department, 403);

        $range = $request->range();

        return DepartmentDayRowResource::collection($range === null
            ? $action->handle($department, $request->day(), $request->perPage(), $request->employeeId(), $request->employmentType(), $request->dayStatus())
            : $action->range($department, $range[0], $range[1], $request->perPage(), $request->employeeId(), $request->employmentType(), $request->dayStatus()));
    }

    /**
     * An employee's monthly totals.
     *
     * Lateness, early leave, absences, worked and overtime minutes for a calendar month (T3).
     */
    public function monthly(MonthlyAttendanceRequest $request, Employee $employee, ShowAttendanceMonthly $action): MonthTotalsResource
    {
        return new MonthTotalsResource($action->handle($employee, $request->year(), $request->month()));
    }

    /**
     * A department's monthly totals.
     *
     * Per employee of the department subtree, plus the department total.
     *
     * @response array{data: array{department_id: string, employees: list<MonthTotalsResource>, total: MonthTotalsResource}}
     */
    public function departmentMonthly(MonthlyAttendanceRequest $request, ShowAttendanceDepartmentMonthly $action): JsonResponse
    {
        $department = $request->department();
        abort_unless($department instanceof Department, 403);

        $totals = $action->handle($department, $request->year(), $request->month(), $request->employmentType());

        return response()->json(['data' => [
            'department_id' => $department->id,
            'employees' => MonthTotalsResource::collection($totals['employees'])->resolve($request),
            'total' => (new MonthTotalsResource($totals['total']))->resolve($request),
        ]]);
    }
}
