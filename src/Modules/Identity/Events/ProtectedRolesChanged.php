<?php

declare(strict_types=1);

namespace Modules\Identity\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** A protected role (ceo, deputy_ceo, hr, system_admin) was granted or removed: the CEO and the Deputy CEO are told; a filled executive seat also gets its waiting-decision notices (V20). */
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
