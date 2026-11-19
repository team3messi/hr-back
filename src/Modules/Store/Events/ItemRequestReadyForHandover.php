<?php

declare(strict_types=1);

namespace Modules\Store\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** K5: an item request got its final approval with something to hand over. Notify the storekeepers. */
final readonly class ItemRequestReadyForHandover implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public string $itemRequestId) {}
}
