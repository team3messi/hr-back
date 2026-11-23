<?php

declare(strict_types=1);

namespace Modules\Custody\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Custody\Models\InventoryCountSchedule;

/** @mixin InventoryCountSchedule */
final class CountScheduleResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            /** Null = every department holding shared custody. */
            'department_id' => $this->department_id,
            /** R7: a one-room schedule; null = the department's rooms (one count per room) and its room-less custody. */
            'room_id' => $this->room_id,
            'frequency' => $this->frequency,
            /** Y-m-d */
            'next_due_on' => $this->next_due_on->toDateString(),
            'is_active' => $this->is_active,
        ];
    }
}
