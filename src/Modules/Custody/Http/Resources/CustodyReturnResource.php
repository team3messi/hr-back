<?php

declare(strict_types=1);

namespace Modules\Custody\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Custody\Models\CustodyReturn;
use Modules\Requests\Http\Resources\AttachmentResource;
use Modules\Shared\Http\Resources\LoadsSummaries;
use Modules\Shared\Support\Summaries;

/** @mixin CustodyReturn */
final class CustodyReturnResource extends JsonResource
{
    use LoadsSummaries;

    /** @return list<string> */
    protected static function summaryRelations(): array
    {
        return ['receivedBy.employee', 'decidedBy.employee'];
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $this->loadSummaries();

        return [
            'id' => $this->id,
            'custody_record_id' => $this->custody_record_id,
            'quantity' => $this->quantity,
            /** good | damaged */
            'condition' => $this->condition,
            'returned_at' => $this->returned_at->toIso8601String(),
            'received_by_user_id' => $this->received_by_user_id,
            /** Summary (display fields only; null when you may not open it). */
            'received_by' => Summaries::user($this->resource->receivedBy, self::viewerOf($request)),
            /** Set when the item went back to stock (good, or a repaired damaged return). */
            'stock_movement_id' => $this->stock_movement_id,
            /** Damaged returns: null until Administration decides; repaired | written_off. */
            'decision' => $this->decision,
            'decided_by_user_id' => $this->decided_by_user_id,
            /** Summary (display fields only; null when you may not open it). */
            'decided_by' => Summaries::user($this->resource->decidedBy, self::viewerOf($request)),
            'decided_at' => $this->decided_at?->toIso8601String(),
            'notes' => $this->notes,
            /** The proof of receipt (open each through GET attachments/{id}/download). */
            'attachments' => AttachmentResource::collection($this->whenLoaded('attachments')),
            /** Lists: the custody record (item, serial, holder). */
            'custody' => $this->whenLoaded('record', fn (): CustodyRecordResource => new CustodyRecordResource($this->record)),
        ];
    }
}
