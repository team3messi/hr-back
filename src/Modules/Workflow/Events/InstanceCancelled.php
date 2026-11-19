<?php

declare(strict_types=1);

namespace Modules\Workflow\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Emitted by the approval engine (dispatched after the database transaction commits).
 * Carries only IDs; listeners load what they need.
 */
final readonly class InstanceCancelled
{
    use Dispatchable;

    /** @param  string  $instanceId  approval_instances.id */
    public function __construct(public string $instanceId) {}
}
