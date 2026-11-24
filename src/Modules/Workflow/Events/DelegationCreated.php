<?php

declare(strict_types=1);

namespace Modules\Workflow\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** A delegation was created (ids only). */
final readonly class DelegationCreated implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public string $delegationId, public ?string $actorUserId) {}
}
