<?php

declare(strict_types=1);

namespace Modules\Workflow\Contracts;

use Carbon\CarbonInterface;
use Modules\Employees\Models\Employee;

/**
 * Tells the approval engine whether an approver is absent on a date (R19). The Leave module binds the real
 * implementation (only approved full/half-day leave counts, E9); the default never reports an absence.
 */
interface AbsenceChecker
{
    public function isAbsentOn(Employee $employee, CarbonInterface $date): bool;
}
