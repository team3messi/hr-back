<?php

declare(strict_types=1);

namespace Modules\Custody\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Custody\Models\InventoryCountSchedule;
use Modules\Shared\Http\Resources\LoadsSummaries;
use Modules\Shared\Support\Summaries;

/** @mixin InventoryCountSchedule */
final class CountScheduleResource extends JsonResource
{
    use LoadsSummaries;

    /** @return list<string> */
    protected static function summaryRelations(): array
    {
        return ['department', 'room'];
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $this->loadSummaries();

        return [
            'id' => $this->id,
            /** Null = every department holding shared custody. */
            'department_id' => $this->department_id,
            /** Summary (display fields only; null when you may not open it). */
            'department' => Summaries::department($this->resource->department),
            /** R7: a one-room schedule; null = the department's rooms (one count per room) and its room-less custody. */
            'room_id' => $this->room_id,
            /** Summary (display fields only; null when you may not open it). */
            'room' => Summaries::room($this->resource->room, self::viewerOf($request)),
            'frequency' => $this->frequency,
            /** Y-m-d */
            'next_due_on' => $this->next_due_on->toDateString(),
            'is_active' => $this->is_active,
        ];
    }
}
