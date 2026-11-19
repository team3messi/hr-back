<?php

declare(strict_types=1);

namespace Modules\Performance\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** Reopened by Administration: the form is not done any more. Ids only, after commit. $evaluatorEmployeeId null = evaluated by Administration. */
final readonly class EvaluationReopened implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public string $evaluationId,
        public string $cycleId,
        public string $departmentId,
        public ?string $evaluatorEmployeeId,
    ) {}
}
