<?php

declare(strict_types=1);

namespace Modules\DepartmentReports\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** M1: last working day of the month: one combined alert (evaluations + report) to a department manager. */
final readonly class MonthEndAlertDue implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    /**
     * @param  list<string>  $departmentIds  the departments they manage that take part
     * @param  int  $evaluationsToDo  forms they will evaluate when the cycle opens
     */
    public function __construct(
        public string $cycleId,
        public string $managerEmployeeId,
        public array $departmentIds,
        public int $evaluationsToDo,
    ) {}
}
