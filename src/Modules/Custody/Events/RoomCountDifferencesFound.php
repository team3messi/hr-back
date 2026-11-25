<?php

declare(strict_types=1);

namespace Modules\Custody\Events;

use Illuminate\Foundation\Events\Dispatchable;

/** R6 / V38: a completed count (room or department) differs from the records (quantity or condition): HR is told. */
final readonly class RoomCountDifferencesFound
{
    use Dispatchable;

    public function __construct(public string $inventoryCountId) {}
}
