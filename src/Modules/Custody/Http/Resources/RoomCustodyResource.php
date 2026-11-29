<?php

declare(strict_types=1);

namespace Modules\Custody\Http\Resources;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Custody\Models\CustodyRecord;
use Modules\Custody\Models\Room;
use Modules\Custody\Services\CustodyRecords;
use Modules\Store\Services\Decimal;

/**
 * A room's contents (R3 / R8): `lines` = its open department custody; `personal` = read-only, the open personal custody
 * of the employees whose room it is (not counted in the room's lines).
 *
 * @property array{room: Room, lines: Collection<int, CustodyRecord>, personal: Collection<int, CustodyRecord>} $resource
 */
final class RoomCustodyResource extends JsonResource
{
    /** @return array{room: RoomResource, lines: list<array{id: string, room_id: string|null, item: array{id: string, code: string|null, name: string, unit: string}, serial_unit: array{id: string, serial_number: string}|null, quantity: string, open_quantity: string, condition: string|null, serial: string|null, notes: string|null, handover: array{id: string, number: string}|null, opened_at: string}>, personal: list<array{id: string, employee: array{id: string, employee_number: string, name: string}|null, item: array{id: string, code: string|null, name: string, unit: string}, serial_unit: array{id: string, serial_number: string}|null, quantity: string, open_quantity: string, opened_at: string}>} */
    public function toArray(Request $request): array
    {
        return [
            'room' => new RoomResource($this->resource['room']),
            /** Department custody in the room, oldest first. condition: new | used | damaged (null until set). */
            'lines' => $this->lineRows(),
            /** Read-only: personal custody of the employees of this room. */
            'personal' => $this->personalRows(),
        ];
    }

    /** @return list<array{id: string, room_id: string|null, item: array{id: string, code: string|null, name: string, unit: string}, serial_unit: array{id: string, serial_number: string}|null, quantity: string, open_quantity: string, condition: string|null, serial: string|null, notes: string|null, handover: array{id: string, number: string}|null, opened_at: string}> */
    private function lineRows(): array
    {
        $rows = [];

        foreach ($this->resource['lines'] as $r) {
            $rows[] = [
                'id' => $r->id,
                'room_id' => $r->room_id,
                ...$this->common($r),
                'condition' => $r->condition?->value,
                /**
                 * Free-text serial of a registered item, or null.
                 *
                 * @var string|null
                 */
                'serial' => $r->serial,
                /** @var string|null */
                'notes' => $r->notes,
                'handover' => $r->relationLoaded('handoverLine') ? ['id' => $r->handoverLine->handover->id, 'number' => $r->handoverLine->handover->number] : null,
                'opened_at' => $r->opened_at->toIso8601String(),
            ];
        }

        return $rows;
    }

    /** @return list<array{id: string, employee: array{id: string, employee_number: string, name: string}|null, item: array{id: string, code: string|null, name: string, unit: string}, serial_unit: array{id: string, serial_number: string}|null, quantity: string, open_quantity: string, opened_at: string}> */
    private function personalRows(): array
    {
        $rows = [];

        foreach ($this->resource['personal'] as $r) {
            $rows[] = [
                'id' => $r->id,
                'employee' => $r->holderEmployee === null ? null : [
                    'id' => $r->holderEmployee->id,
                    'employee_number' => $r->holderEmployee->employee_number,
                    'name' => $r->holderEmployee->translatedName(),
                ],
                ...$this->common($r),
                'opened_at' => $r->opened_at->toIso8601String(),
            ];
        }

        return $rows;
    }

    /** @return array{item: array{id: string, code: string|null, name: string, unit: string}, serial_unit: array{id: string, serial_number: string}|null, quantity: string, open_quantity: string} */
    private function common(CustodyRecord $r): array
    {
        return [
            'item' => ['id' => $r->item->id, 'code' => $r->item->code, 'name' => $r->item->name, 'unit' => $r->item->unit->value],
            /** Serial-tracked stock unit, or null. */
            'serial_unit' => $r->unit === null ? null : ['id' => $r->unit->id, 'serial_number' => $r->unit->serial_number],
            'quantity' => $r->quantity,
            'open_quantity' => Decimal::sub(
                Decimal::sub(CustodyRecords::decimal($r->quantity), CustodyRecords::decimal($r->getAttribute('returns_sum_quantity'))),
                CustodyRecords::decimal($r->getAttribute('write_offs_sum_quantity')),
            ),
        ];
    }
}
