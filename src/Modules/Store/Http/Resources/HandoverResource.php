<?php

declare(strict_types=1);

namespace Modules\Store\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Requests\Http\Resources\AttachmentResource;
use Modules\Store\Models\Handover;
use Modules\Store\Models\HandoverLine;
use Modules\Store\Services\Decimal;

/** @mixin Handover */
final class HandoverResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $handover = $this->resource;

        return [
            'id' => $handover->id,
            /** HO-YYYY-NNNN */
            'number' => $handover->number,
            'item_request_id' => $handover->item_request_id,
            /** employee | department */
            'recipient_type' => $handover->recipient_type,
            'recipient_employee' => $this->whenLoaded('recipientEmployee', fn (): ?array => $handover->recipientEmployee === null ? null : [
                'id' => $handover->recipientEmployee->id, 'name' => $handover->recipientEmployee->translatedName(),
            ]),
            'recipient_department' => $this->whenLoaded('recipientDepartment', fn (): ?array => $handover->recipientDepartment === null ? null : [
                'id' => $handover->recipientDepartment->id, 'name' => $handover->recipientDepartment->name,
            ]),
            'received_by' => $this->whenLoaded('receivedBy', fn (): array => ['id' => $handover->receivedBy->id, 'name' => $handover->receivedBy->translatedName()]),
            'handed_over_by_user_id' => $handover->handed_over_by_user_id,
            'handed_over_at' => $handover->handed_over_at->toIso8601String(),
            /** Required for a direct handover (no request); "transfer" for K8 transfers. */
            'reason' => $handover->reason,
            'notes' => $handover->notes,
            /** K2: set when the receiving employee confirmed receipt in the app. */
            'acknowledged_at' => $handover->acknowledged_at?->toIso8601String(),
            'transferred_from_custody_id' => $handover->transferred_from_custody_id,
            'lines' => $this->whenLoaded('lines', fn (): array => $handover->lines->map(fn (HandoverLine $line): array => [
                'id' => $line->id,
                'item' => ['id' => $line->item->id, 'name' => $line->item->name, 'unit' => $line->item->unit, 'kind' => $line->item->kind],
                'unit' => $line->unit === null ? null : ['id' => $line->unit->id, 'serial_number' => $line->unit->serial_number],
                'quantity' => Decimal::display($line->quantity),
            ])->values()->all()),
            /** Scan of the paper-signed record (optional). */
            'attachments' => AttachmentResource::collection($this->whenLoaded('attachments')),
        ];
    }
}
