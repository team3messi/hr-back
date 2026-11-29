<?php

declare(strict_types=1);

namespace Modules\Custody\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Custody\Models\InventoryCount;
use Modules\Custody\Models\InventoryCountFile;
use Modules\Custody\Models\InventoryCountLine;
use Modules\Custody\Services\RoomCountDifferences;
use Modules\Shared\Http\Resources\LoadsSummaries;
use Modules\Shared\Support\Summaries;
use Modules\Store\Services\Decimal;

/** @mixin InventoryCount */
class InventoryCountResource extends JsonResource
{
    use LoadsSummaries;

    /** @return list<string> */
    protected static function summaryRelations(): array
    {
        return ['countedBy', 'reviewedBy.employee'];
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $this->loadSummaries();

        return [
            'id' => $this->id,
            'department' => $this->whenLoaded('department', fn (): array => ['id' => $this->department->id, 'name' => $this->department->name]),
            /** R7: the room counted; null = the department's room-less shared custody. */
            'room' => $this->whenLoaded('room', fn (): ?array => $this->room === null ? null : ['id' => $this->room->id, 'name' => $this->room->name]),
            /** R6: a room count's electronic signature (the room's responsible, at submit); null until signed. */
            'signed_by' => $this->whenLoaded('signedBy', fn (): ?array => $this->signedBy === null ? null : ['id' => $this->signedBy->id, 'name' => $this->signedBy->translatedName()]),
            'signed_at' => $this->signed_at?->toIso8601String(),
            /** Y-m-d */
            'due_on' => $this->due_on->toDateString(),
            /** open | completed (V38: a submitted count is final) */
            'status' => $this->status,
            'counted_by_employee_id' => $this->counted_by_employee_id,
            /** Summary (display fields only; null when you may not open it). */
            'counted_by' => Summaries::employee($this->resource->countedBy, self::viewerOf($request)),
            'submitted_at' => $this->submitted_at?->toIso8601String(),
            'reviewed_by_user_id' => $this->reviewed_by_user_id,
            /** Summary (display fields only; null when you may not open it). */
            'reviewed_by' => Summaries::user($this->resource->reviewedBy, self::viewerOf($request)),
            'reviewed_at' => $this->reviewed_at?->toIso8601String(),
            'notes' => $this->notes,
            /**
             * Lines whose counted quantity differs from the expected one (flag only, C4: Administration then writes off /
             * adjusts). A room count: the RECORDS whose counted quantity or condition differs from the room's record.
             */
            'discrepancy_count' => $this->whenLoaded('lines', fn (): int => $this->room_id !== null ? $this->roomDifferences() : $this->lines->filter(
                fn (InventoryCountLine $line): bool => $line->counted_quantity !== null && Decimal::cmp($line->counted_quantity, $line->expected_quantity) !== 0,
            )->count()),
            /**
             * V49: the files the count was filled from (download: `GET inventory-counts/{id}/files/{file_id}`).
             *
             * @var list<array{id: string, name: string, format: string, size: int, rows_read: int, rows_matched: int, uploaded_at: string}>
             */
            'files' => $this->whenLoaded('files', fn (): array => $this->files->map(fn (InventoryCountFile $f): array => [
                'id' => $f->id,
                'name' => $f->file_name,
                'format' => $f->format,
                'size' => $f->file_size,
                'rows_read' => $f->rows_read,
                'rows_matched' => $f->rows_matched,
                'uploaded_at' => $f->created_at->toIso8601String(),
            ])->all()),
            'lines' => $this->whenLoaded('lines', fn (): array => $this->lineRows()),
        ];
    }

    private function roomDifferences(): int
    {
        return count(array_filter(
            app(RoomCountDifferences::class)->perRecord($this->resource),
            fn (array $d): bool => $d['quantity_differs'] || $d['condition_differs'],
        ));
    }

    /**
     * @return list<array{id: string, custody_record_id: string, item: array{id: string, name: string}|null, expected_quantity: string, counted_quantity: string|null, difference: string|null, has_discrepancy: bool, condition: string|null, note: string|null}>
     */
    private function lineRows(): array
    {
        $rows = [];

        foreach ($this->lines as $line) {
            $rows[] = [
                'id' => $line->id,
                'custody_record_id' => $line->custody_record_id,
                'item' => $line->relationLoaded('record') && $line->record->relationLoaded('item')
                    ? ['id' => $line->record->item->id, 'name' => $line->record->item->name] : null,
                'expected_quantity' => $line->expected_quantity,
                /**
                 * @var string|null
                 */
                'counted_quantity' => $line->counted_quantity,
                /**
                 * counted − expected; null until counted.
                 *
                 * @var string|null
                 */
                'difference' => $line->counted_quantity === null ? null : Decimal::sub($line->counted_quantity, $line->expected_quantity),
                'has_discrepancy' => $line->counted_quantity !== null && Decimal::cmp($line->counted_quantity, $line->expected_quantity) !== 0,
                /**
                 * good | damaged; a room count: new | used | damaged (a record split by condition has several lines).
                 *
                 * @var string|null
                 */
                'condition' => $line->condition,
                /**
                 * @var string|null
                 */
                'note' => $line->note,
            ];
        }

        return $rows;
    }
}
