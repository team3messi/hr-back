<?php

declare(strict_types=1);

namespace Modules\Attendance\Contracts;

use Carbon\CarbonImmutable;
use Modules\Employees\Models\Employee;
use Modules\Organization\Models\Department;

/**
 * Monthly attendance totals (T3: lateness and early leave totalled per month; shown to the employee, the
 * manager and HR, and next to the monthly evaluation). Defined by the views, IMPLEMENTED by the
 * calculation from attendance_days, and bound in its CalculationRegistrar.
 *
 * Both methods read the computed attendance_days of the calendar month (1st to last day, both included);
 * dates not computed yet simply don't count.
 */
interface MonthlyTotals
{
    public function forEmployee(Employee $employee, int $year, int $month): EmployeeMonthTotals;

    /**
     * One entry per employee of the department AND its whole subtree who is active, or who has at least one
     * attendance day in that month (so employees terminated mid-month still appear). Ordered by employee number.
     *
     * @return list<EmployeeMonthTotals>
     */
    public function forDepartment(Department $department, int $year, int $month): array;

    /**
     * Totals of these employees over any span of days (both ends included), for the period reports. `year` and
     * `month` of each entry are those of $from. Employees without attendance days get zeros.
     *
     * @param  list<string>  $employeeIds
     * @return array<string, EmployeeMonthTotals> keyed by employee id
     */
    public function forPeriod(array $employeeIds, CarbonImmutable $from, CarbonImmutable $to): array;
}
