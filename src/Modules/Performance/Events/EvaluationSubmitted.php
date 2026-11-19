<?php

declare(strict_types=1);

namespace Modules\Performance\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** Submitted (or EXCLUDED: both make the form done) for the completion rule (M1). Ids only, after commit. $evaluatorEmployeeId null = evaluated by Administration. */
final readonly class EvaluationSubmitted implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public string $evaluationId,
        public string $cycleId,
        public string $departmentId,
        public ?string $evaluatorEmployeeId,
    ) {}
}
