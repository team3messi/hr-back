<?php

declare(strict_types=1);

namespace Modules\Workflow\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Emitted by the approval engine (dispatched after the database transaction commits).
 * Carries only IDs; listeners load what they need.
 */
final readonly class StepEscalated
{
    use Dispatchable;

    /** @param  string  $stepId  approval_instance_steps.id */
    public function __construct(public string $stepId) {}
}
