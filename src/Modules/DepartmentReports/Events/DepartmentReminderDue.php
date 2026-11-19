<?php

declare(strict_types=1);

namespace Modules\DepartmentReports\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** M1/M8: ONE daily reminder (working days) per manager, listing their incomplete departments of a cycle. */
final readonly class DepartmentReminderDue implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    /** @param  list<string>  $departmentCycleIds  the manager's incomplete department_cycles */
    public function __construct(
        public string $cycleId,
        public string $managerEmployeeId,
        public array $departmentCycleIds,
    ) {}
}
