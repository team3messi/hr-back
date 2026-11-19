<?php

declare(strict_types=1);

namespace Modules\Identity\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** A protected role (hr, administration, ceo, deputy_ceo, owner) was granted or removed: the owners and CEO are told. */
final class ProtectedRolesChanged implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    /**
     * @param  list<string>  $added
     * @param  list<string>  $removed
     */
    public function __construct(
        public readonly string $userId,
        public readonly array $added,
        public readonly array $removed,
        public readonly ?string $actorUserId,
    ) {}
}
