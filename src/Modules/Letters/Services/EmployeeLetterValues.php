<?php

declare(strict_types=1);

namespace Modules\Letters\Services;

use Modules\Employees\Models\Employee;

/** The common placeholder values of an employee (Arabic names): employee_name, employee_number, department, job_title. */
final class EmployeeLetterValues
{
    /** @return array<string, string> */
    public function for(Employee $employee): array
    {
        return [
            'employee_name' => $employee->full_name_ar,
            'employee_number' => $employee->employee_number,
            'department' => $employee->department->name_ar,
            'job_title' => $employee->jobTitle->name_ar,
        ];
    }
}
