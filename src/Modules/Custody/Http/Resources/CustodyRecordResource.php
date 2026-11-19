<?php

declare(strict_types=1);

namespace Modules\Custody\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Custody\Models\CustodyRecord;
use Modules\Custody\Services\CustodyRecords;
use Modules\Store\Services\Decimal;

/** @mixin CustodyRecord */
final class CustodyRecordResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $returned = $this->resource->getAttribute('returns_sum_quantity');
        $writtenOff = $this->resource->getAttribute('write_offs_sum_quantity');

        return [
            'id' => $this->id,
            'item' => $this->whenLoaded('item', fn (): array => [
                'id' => $this->item->id,
                'code' => $this->item->code,
                'name' => $this->item->name,
                'unit' => $this->item->unit,
            ]),
            /** Serial unit (serial-tracked items), or null. */
            'unit' => $this->whenLoaded('unit', fn (): ?array => $this->unit === null ? null : ['id' => $this->unit->id, 'serial_number' => $this->unit->serial_number]),
            /** Quantity handed over (decimal string). */
            'quantity' => $this->quantity,
            /** Quantity still held: quantity − returned − written off. */
            'open_quantity' => $this->when($this->resource->hasAttribute('returns_sum_quantity'), fn (): string => Decimal::sub(
                Decimal::sub(CustodyRecords::decimal($this->quantity), CustodyRecords::decimal($returned)),
                CustodyRecords::decimal($writtenOff),
            )),
            /** employee (personal) | department (shared) */
            'holder_type' => $this->holder_type,
            'holder_employee_id' => $this->holder_employee_id,
            'holder_department_id' => $this->holder_department_id,
            /** open | returned | written_off | transferred */
            'status' => $this->status,
            'handover' => $this->whenLoaded('handoverLine', fn (): array => [
                'id' => $this->handoverLine->handover->id,
                'number' => $this->handoverLine->handover->number,
                /** Until acknowledged, the custody is not the holder's personal responsibility (K2). */
                'acknowledged_at' => $this->handoverLine->handover->acknowledged_at?->toIso8601String(),
            ]),
            'opened_at' => $this->opened_at->toIso8601String(),
            'closed_at' => $this->closed_at?->toIso8601String(),
            'close_reason' => $this->close_reason,
        ];
    }
}
