<?php

declare(strict_types=1);

namespace Modules\Custody\Events;

use Illuminate\Foundation\Events\Dispatchable;

/** A damaged return was decided (repaired / written off): the holder is told. Dispatched after commit; $actorUserId is never notified. */
final readonly class DamagedReturnDecided
{
    use Dispatchable;

    public function __construct(public string $custodyReturnId, public ?string $actorUserId) {}
}
