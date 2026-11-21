<?php

declare(strict_types=1);

namespace Modules\Custody\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Custody\Models\CustodyReturn;

/** @mixin CustodyReturn */
final class CustodyReturnResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'custody_record_id' => $this->custody_record_id,
            'quantity' => $this->quantity,
            /** good | damaged */
            'condition' => $this->condition,
            'returned_at' => $this->returned_at->toIso8601String(),
            'received_by_user_id' => $this->received_by_user_id,
            /** Set when the item went back to stock (good, or a repaired damaged return). */
            'stock_movement_id' => $this->stock_movement_id,
            /** Damaged returns: null until Administration decides; repaired | written_off. */
            'decision' => $this->decision,
            'decided_by_user_id' => $this->decided_by_user_id,
            'decided_at' => $this->decided_at?->toIso8601String(),
            'notes' => $this->notes,
            /** Lists: the custody record (item, serial, holder). */
            'custody' => $this->whenLoaded('record', fn (): CustodyRecordResource => new CustodyRecordResource($this->record)),
        ];
    }
}
