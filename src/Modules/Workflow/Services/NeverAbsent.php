<?php

declare(strict_types=1);

namespace Modules\Workflow\Services;

use Carbon\CarbonInterface;
use Modules\Employees\Models\Employee;
use Modules\Workflow\Contracts\AbsenceChecker;

/** Default AbsenceChecker until the Leave module binds its own. */
final class NeverAbsent implements AbsenceChecker
{
    public function isAbsentOn(Employee $employee, CarbonInterface $date): bool
    {
        return false;
    }
}
