<?php

declare(strict_types=1);

namespace Modules\Attendance\Actions;

use Modules\Attendance\Contracts\EmployeeMonthTotals;
use Modules\Attendance\Contracts\MonthlyTotals;
use Modules\Employees\Models\Employee;

/** An employee's monthly attendance totals (T3). */
final readonly class ShowAttendanceMonthly
{
    public function __construct(private MonthlyTotals $totals) {}

    public function handle(Employee $employee, int $year, int $month): EmployeeMonthTotals
    {
        return $this->totals->forEmployee($employee, $year, $month);
    }
}
