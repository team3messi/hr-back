<?php

declare(strict_types=1);

namespace Modules\Custody\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Modules\Custody\Enums\CountStatus;
use Modules\Custody\Enums\CustodyStatus;
use Modules\Custody\Enums\HolderType;
use Modules\Custody\Models\CustodyRecord;
use Modules\Custody\Models\InventoryCount;

/**
 * Opens one inventory count with its lines (K7, R6, R7), shared by the daily schedule job and the ad-hoc
 * `POST inventory-counts` (V38). A target is a room (its custody) or a department's room-less shared custody.
 */
final readonly class InventoryCountOpener
{
    public function __construct(private CustodyRecords $records) {}

    /** Whether the target already has an open count (one per room; one room-less per department). */
    public function hasOpen(string $departmentId, ?string $roomId): bool
    {
        return InventoryCount::query()->where('status', CountStatus::Open)
            ->when($roomId === null, fn (Builder $q) => $q->where('department_id', $departmentId)->whereNull('room_id'))
            ->when($roomId !== null, fn (Builder $q) => $q->where('room_id', $roomId))
            ->exists();
    }

    /**
     * The open shared custody the target counts.
     *
     * @return Collection<int, CustodyRecord>
     */
    public function records(string $departmentId, ?string $roomId): Collection
    {
        return CustodyRecord::query()->where('status', CustodyStatus::Open)->where('holder_type', HolderType::Department)
            ->when($roomId === null, fn (Builder $q) => $q->where('holder_department_id', $departmentId)->whereNull('room_id'))
            ->when($roomId !== null, fn (Builder $q) => $q->where('room_id', $roomId))
            ->orderBy('opened_at')->orderBy('id')
            ->get();
    }

    /**
     * Creates the count and its lines in a savepoint: expected = the open quantity; a room count starts as the room's
     * record (quantity and condition), the counter corrects what differs (R6).
     *
     * @param  Collection<int, CustodyRecord>  $records
     *
     * @throws UniqueConstraintViolationException another open count of the same target (partial unique indexes)
     */
    public function open(string $departmentId, ?string $roomId, string $dueOn, ?string $scheduleId, Collection $records): InventoryCount
    {
        return DB::transaction(function () use ($departmentId, $roomId, $dueOn, $scheduleId, $records): InventoryCount {
            $count = InventoryCount::query()->create([
                'schedule_id' => $scheduleId,
                'department_id' => $departmentId,
                'room_id' => $roomId,
                'due_on' => $dueOn,
                'status' => CountStatus::Open,
            ]);

            foreach ($records as $record) {
                $this->addLine($count, $record);
            }

            return $count;
        });
    }

    /**
     * V49: shared custody that reaches a target while its count is open (a room registration, a handover, a transfer,
     * an import) joins that count, so a count opened on an empty room is not left empty for good.
     */
    public function join(CustodyRecord $record): void
    {
        if ($record->status !== CustodyStatus::Open || $record->holder_type !== HolderType::Department || $record->holder_department_id === null) {
            return;
        }

        $count = InventoryCount::query()->where('status', CountStatus::Open)
            ->when($record->room_id === null, fn (Builder $q) => $q->where('department_id', $record->holder_department_id)->whereNull('room_id'))
            ->when($record->room_id !== null, fn (Builder $q) => $q->where('room_id', $record->room_id))
            ->first();

        if ($count instanceof InventoryCount && ! $count->lines()->where('custody_record_id', $record->id)->exists()) {
            $this->addLine($count, $record);
        }
    }

    /** Expected = the open quantity; a room line starts as the room's record (quantity and condition), R6. */
    private function addLine(InventoryCount $count, CustodyRecord $record): void
    {
        $expected = $this->records->openQuantity($record);
        $count->lines()->create($count->room_id === null
            ? ['custody_record_id' => $record->id, 'expected_quantity' => $expected]
            : ['custody_record_id' => $record->id, 'expected_quantity' => $expected, 'counted_quantity' => $expected, 'condition' => $record->condition?->value]);
    }
}
