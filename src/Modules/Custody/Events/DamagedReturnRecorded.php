<?php

declare(strict_types=1);

namespace Modules\Custody\Events;

use Illuminate\Foundation\Events\Dispatchable;

/** A good-or-damaged return was recorded as DAMAGED: the write-off deciders decide it (K3, C2). Dispatched after commit; $actorUserId is never notified. */
final readonly class DamagedReturnRecorded
{
    use Dispatchable;

    public function __construct(public string $custodyReturnId, public ?string $actorUserId) {}
}
