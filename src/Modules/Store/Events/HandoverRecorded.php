<?php

declare(strict_types=1);

namespace Modules\Store\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** K2/K8: a handover record was created (request, direct or transfer). The receiving employee must acknowledge it. */
final readonly class HandoverRecorded implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public string $handoverId) {}
}
