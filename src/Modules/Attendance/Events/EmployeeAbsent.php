<?php

declare(strict_types=1);

namespace Modules\Attendance\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** T2: an unexcused absence was detected (nightly, for the previous day). Notify the employee + their manager. */
final readonly class EmployeeAbsent implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public string $employeeId, public string $date) {}
}
