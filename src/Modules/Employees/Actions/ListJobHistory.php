<?php

declare(strict_types=1);

namespace Modules\Employees\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Modules\Employees\Models\Employee;
use Modules\Employees\Models\EmployeeJobHistory;

final class ListJobHistory
{
    /** @return LengthAwarePaginator<int, EmployeeJobHistory> newest period first */
    public function handle(Employee $employee, int $perPage): LengthAwarePaginator
    {
        return $employee->jobHistory()
            ->with(['department', 'jobTitle'])
            ->paginate($perPage);
    }
}
