<?php

declare(strict_types=1);

namespace Modules\Custody\Events;

use Illuminate\Foundation\Events\Dispatchable;

/** R6: a signed room count differs from the room's records (quantity or condition): HR reviews it. */
final readonly class RoomCountDifferencesFound
{
    use Dispatchable;

    public function __construct(public string $inventoryCountId) {}
}
