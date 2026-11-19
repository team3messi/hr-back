<?php

declare(strict_types=1);

namespace Modules\DepartmentReports\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** M1/M8: the escalation day: one alert to Administration listing late departments (now flagged Late). */
final readonly class DepartmentsEscalated implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    /**
     * @param  list<string>  $lateDepartmentCycleIds  department_cycles ids now flagged Late
     * @param  int  $administrationFormsRemaining  top-level managers' forms (evaluated by Administration) still open
     */
    public function __construct(
        public string $cycleId,
        public array $lateDepartmentCycleIds,
        public int $administrationFormsRemaining,
    ) {}
}
