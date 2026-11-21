<?php

declare(strict_types=1);

namespace Modules\Identity\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** V9: a role's sensitive permissions (or the system_admin role) changed: the CEO and Deputy CEO are told. */
final readonly class SensitivePermissionsChanged implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    /**
     * @param  list<string>  $added
     * @param  list<string>  $removed
     */
    public function __construct(
        public string $roleName,
        public array $added,
        public array $removed,
        public ?string $actorUserId,
    ) {}
}
