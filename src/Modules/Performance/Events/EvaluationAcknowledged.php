<?php

declare(strict_types=1);

namespace Modules\Performance\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** The employee acknowledged their evaluation. Ids only, after commit. */
final readonly class EvaluationAcknowledged implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public string $evaluationId) {}
}
