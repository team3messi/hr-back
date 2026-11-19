<?php

declare(strict_types=1);

namespace Modules\Store\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** K6: an item's stock dropped below its minimum (once per crossing). Notify the storekeeper + Administration. */
final readonly class StockBelowMinimum implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public string $itemId,
        /** decimal string */
        public string $currentStock,
        /** decimal string */
        public string $minStock,
    ) {}
}
