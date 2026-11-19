<?php

declare(strict_types=1);

namespace Modules\Custody\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Custody\Models\InventoryCount;
use Modules\Custody\Models\InventoryCountLine;
use Modules\Store\Services\Decimal;

/** @mixin InventoryCount */
final class InventoryCountResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'department' => $this->whenLoaded('department', fn (): array => ['id' => $this->department->id, 'name' => $this->department->name]),
            /** Y-m-d */
            'due_on' => $this->due_on->toDateString(),
            /** open | submitted | reviewed */
            'status' => $this->status,
            'counted_by_employee_id' => $this->counted_by_employee_id,
            'submitted_at' => $this->submitted_at?->toIso8601String(),
            'reviewed_by_user_id' => $this->reviewed_by_user_id,
            'reviewed_at' => $this->reviewed_at?->toIso8601String(),
            'notes' => $this->notes,
            /** Lines whose counted quantity differs from the expected one (flag only, C4: Administration then writes off / adjusts). */
            'discrepancy_count' => $this->whenLoaded('lines', fn (): int => $this->lines->filter(
                fn (InventoryCountLine $line): bool => $line->counted_quantity !== null && Decimal::cmp($line->counted_quantity, $line->expected_quantity) !== 0,
            )->count()),
            'lines' => $this->whenLoaded('lines', fn (): array => $this->lines->map(fn (InventoryCountLine $line): array => [
                'id' => $line->id,
                'custody_record_id' => $line->custody_record_id,
                'item' => $line->relationLoaded('record') && $line->record->relationLoaded('item')
                    ? ['id' => $line->record->item->id, 'name' => $line->record->item->name] : null,
                'expected_quantity' => $line->expected_quantity,
                'counted_quantity' => $line->counted_quantity,
                /** counted − expected; null until counted. */
                'difference' => $line->counted_quantity === null ? null : Decimal::sub($line->counted_quantity, $line->expected_quantity),
                'has_discrepancy' => $line->counted_quantity !== null && Decimal::cmp($line->counted_quantity, $line->expected_quantity) !== 0,
                'condition' => $line->condition,
                'note' => $line->note,
            ])->values()->all()),
        ];
    }
}
