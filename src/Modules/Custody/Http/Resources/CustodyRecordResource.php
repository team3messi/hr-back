<?php

declare(strict_types=1);

namespace Modules\Custody\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Custody\Enums\CountStatus;
use Modules\Custody\Models\CustodyRecord;
use Modules\Custody\Services\CustodyAbilities;
use Modules\Custody\Services\CustodyRecords;
use Modules\Identity\Models\User;
use Modules\Store\Services\Decimal;

/** @mixin CustodyRecord */
final class CustodyRecordResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $returned = $this->resource->getAttribute('returns_sum_quantity');
        $writtenOff = $this->resource->getAttribute('write_offs_sum_quantity');

        $viewer = $request->user();

        return [
            'id' => $this->id,
            /** F3: true ⇔ POST custody/{id}/return | transfer | write-off answers 2xx now. */
            'abilities' => $this->abilities($viewer instanceof User ? $viewer : null, $this->resource->hasAttribute('returns_sum_quantity')
                ? Decimal::sub(Decimal::sub(CustodyRecords::decimal($this->quantity), CustodyRecords::decimal($returned)), CustodyRecords::decimal($writtenOff))
                : null),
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
            'holder_employee' => $this->whenLoaded('holderEmployee', fn (): ?array => $this->holderEmployee === null ? null : ['id' => $this->holderEmployee->id, 'employee_number' => $this->holderEmployee->employee_number, 'name' => $this->holderEmployee->translatedName()]),
            'holder_department' => $this->whenLoaded('holderDepartment', fn (): ?array => $this->holderDepartment === null ? null : ['id' => $this->holderDepartment->id, 'name' => $this->holderDepartment->name]),
            /** open | returned | written_off | transferred */
            'status' => $this->status,
            'handover' => $this->whenLoaded('handoverLine', fn (): array => [
                'id' => $this->handoverLine->handover->id,
                'number' => $this->handoverLine->handover->number,
                /** Until acknowledged, the custody is not the holder's personal responsibility (K2). */
                'acknowledged_at' => $this->handoverLine->handover->acknowledged_at?->toIso8601String(),
                /** The user who handed it over; null when the handover has no recorded user (legacy rows). */
                'handed_over_by' => $this->handoverLine->handover->handedOverBy === null ? null : [
                    'id' => $this->handoverLine->handover->handedOverBy->id,
                    'name' => $this->handoverLine->handover->handedOverBy->name,
                ],
                'handed_over_at' => $this->handoverLine->handover->handed_over_at->toIso8601String(),
            ]),
            'opened_at' => $this->opened_at->toIso8601String(),
            'closed_at' => $this->closed_at?->toIso8601String(),
            'close_reason' => $this->close_reason,
            /** Detail only: returns, oldest first. */
            'returns' => CustodyReturnResource::collection($this->whenLoaded('returns')),
            /** Detail only: write-offs (incl. damaged returns written off). */
            'write_offs' => $this->whenLoaded('writeOffs', fn (): array => $this->writeOffRows()),
            /** Detail only: inventory counts that included this record, newest first. */
            'counts' => $this->whenLoaded('countLines', fn (): array => $this->countRows()),
        ];
    }

    /** @return array{return: bool, transfer: bool, write_off: bool} */
    private function abilities(?User $viewer, ?string $openQuantity): array
    {
        return app(CustodyAbilities::class)->for($viewer, $this->resource, $openQuantity);
    }

    /** @return list<array{id: string, quantity: string, reason: string, custody_return_id: string|null, approved_by_user_id: string|null, occurred_at: string}> */
    private function writeOffRows(): array
    {
        $rows = [];

        foreach ($this->writeOffs as $w) {
            $rows[] = [
                'id' => $w->id,
                'quantity' => $w->quantity,
                'reason' => $w->reason,
                /** @var string|null */
                'custody_return_id' => $w->custody_return_id,
                /** @var string|null */
                'approved_by_user_id' => $w->approved_by_user_id,
                'occurred_at' => $w->occurred_at->toIso8601String(),
            ];
        }

        return $rows;
    }

    /** @return list<array{inventory_count_id: string, due_on: string, count_status: CountStatus, expected_quantity: string, counted_quantity: string|null, condition: string|null, note: string|null}> */
    private function countRows(): array
    {
        $rows = [];

        foreach ($this->countLines as $line) {
            $rows[] = [
                'inventory_count_id' => $line->inventory_count_id,
                'due_on' => $line->count->due_on->toDateString(),
                'count_status' => $line->count->status,
                'expected_quantity' => $line->expected_quantity,
                /** @var string|null */
                'counted_quantity' => $line->counted_quantity,
                /** @var string|null */
                'condition' => $line->condition,
                /** @var string|null */
                'note' => $line->note,
            ];
        }

        return $rows;
    }
}
