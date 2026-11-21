<?php

declare(strict_types=1);

namespace Modules\Identity\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** V9: a temporary password was issued for an account holding a sensitive role (ids only). */
final readonly class SensitivePasswordIssued implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    /** @param  list<string>  $roles */
    public function __construct(public string $userId, public array $roles, public ?string $actorUserId) {}
}
