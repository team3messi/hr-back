<?php

declare(strict_types=1);

namespace Modules\Performance\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** HR responded to the employee's comment / objection (→ the employee and the evaluator). Ids only, after commit. */
final readonly class EvaluationResponded implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public string $evaluationId) {}
}
