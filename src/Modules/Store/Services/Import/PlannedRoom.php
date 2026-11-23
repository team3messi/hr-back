<?php

declare(strict_types=1);

namespace Modules\Store\Services\Import;

use Modules\Custody\Enums\CustodyCondition;
use Modules\Custody\Models\Room;

/**
 * One room sheet to apply as a registration handover (ROOMS_PLAN R4-2, R10). Each line names an existing active
 * returnable item (item_id) or a new one by name (item_name); a mixed condition is already split into lines.
 */
final readonly class PlannedRoom
{
    /** @param  list<array{item_id: string|null, item_name: string|null, quantity: string, condition: CustodyCondition, serial: string|null, notes: string|null}>  $lines */
    public function __construct(
        public string $sheet,
        public Room $room,
        public array $lines,
    ) {}
}
