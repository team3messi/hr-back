<?php

declare(strict_types=1);

namespace Modules\Store\Events;

use Illuminate\Foundation\Events\Dispatchable;

/** K2: a handover is still not acknowledged by its receiver after the reminder delay (daily run): the receiver is reminded. */
final readonly class HandoverAcknowledgmentDue
{
    use Dispatchable;

    public function __construct(public string $handoverId) {}
}
