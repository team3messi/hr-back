<?php

declare(strict_types=1);

namespace Modules\Workflow\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** A delegation was revoked (by a person, or by the system at the delegator's termination: actor null) (ids only). */
final readonly class DelegationRevoked implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public string $delegationId, public ?string $actorUserId) {}
}
