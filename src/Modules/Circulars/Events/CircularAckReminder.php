<?php

declare(strict_types=1);

namespace Modules\Circulars\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** A recipient still has to acknowledge a mandatory circular (decision #14). */
final readonly class CircularAckReminder implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public string $recipientId) {}
}
