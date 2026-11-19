<?php

declare(strict_types=1);

namespace Modules\DepartmentReports\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** M3: one reminder to the employee 2 working days after their evaluation was submitted and not acknowledged. */
final readonly class EvaluationAcknowledgmentDue implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public string $evaluationId,
    ) {}
}
