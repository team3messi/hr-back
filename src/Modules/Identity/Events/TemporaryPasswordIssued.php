<?php

declare(strict_types=1);

namespace Modules\Identity\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** H-01: a readable temporary password was issued for a never-used account; its holder is told. Ids only. */
final readonly class TemporaryPasswordIssued implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public string $userId, public ?string $actorUserId) {}
}
