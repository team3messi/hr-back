<?php

declare(strict_types=1);

namespace Modules\Custody\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** K7 count lifecycle notification trigger (dispatched after commit by the daily count job). */
final readonly class InventoryCountReminder implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public string $inventoryCountId) {}
}
