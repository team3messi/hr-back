<?php

declare(strict_types=1);

namespace Modules\Attendance\Contracts;

use Modules\Employees\Models\Employee;
use Modules\Organization\Models\Department;

/**
 * Monthly attendance totals (T3: lateness and early leave totalled per month; shown to the employee, the
 * manager and HR, and next to the evaluation in Phase 6). Defined by the views (worker 3), IMPLEMENTED by the
 * calculation (worker 2) from attendance_days, and bound in its CalculationRegistrar.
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
}
