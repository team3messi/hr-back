<?php

declare(strict_types=1);

namespace Modules\Custody\Events;

use Illuminate\Foundation\Events\Dispatchable;

/** A department (non-room) inventory count was submitted: the reviewers review it. Dispatched after commit; $actorUserId is never notified. */
final readonly class InventoryCountSubmitted
{
    use Dispatchable;

    public function __construct(public string $inventoryCountId, public ?string $actorUserId) {}
}
