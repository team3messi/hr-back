<?php

declare(strict_types=1);

namespace Modules\Employees\Services;

use Modules\Employees\Models\Contract;
use Modules\Employees\Models\Employee;
use Modules\Employees\Models\EmployeeJobHistory;

/** V52: whether any record (deleted ones too) carries an employment type. */
final class EmploymentTypeUsage
{
    public function isUsed(string $code): bool
    {
        return Employee::query()->withoutGlobalScopes()->where('employment_type', $code)->exists()
            || Contract::query()->withoutGlobalScopes()->where('type', $code)->exists()
            || EmployeeJobHistory::query()->withoutGlobalScopes()->where('employment_type', $code)->exists();
    }
}
