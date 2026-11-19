<?php

declare(strict_types=1);

namespace Modules\Performance\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** The employee commented on their evaluation; an objection notifies HR (EV2). Ids only, after commit. */
final readonly class EvaluationCommented implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public string $evaluationId, public bool $isObjection) {}
}
