<?php

declare(strict_types=1);

namespace Modules\Custody\Services;

use Modules\Custody\Models\Room;
use Modules\Employees\Models\Employee;
use Modules\Shared\Services\OwnRecordGuard;

/**
 * The members of a room are the employees whose `room_id` is the room (R8). Setting them from the room replaces the
 * whole list: those listed get the room (leaving any other room), those no longer listed lose it. Every change goes
 * through the model so the employee audit trail records it.
 */
final class RoomMembers
{
    /** @param  list<string>  $employeeIds active employees (validated) */
    public function sync(Room $room, array $employeeIds): void
    {
        $ids = array_values(array_unique(array_map(OwnRecordGuard::canonical(...), $employeeIds)));

        Employee::query()->where('room_id', $room->id)->whereNotIn('id', $ids)->get()
            ->each(fn (Employee $e) => $e->update(['room_id' => null]));

        Employee::query()->whereIn('id', $ids)
            ->where(fn ($q) => $q->whereNull('room_id')->orWhere('room_id', '!=', $room->id))->get()
            ->each(fn (Employee $e) => $e->update(['room_id' => $room->id]));
    }
}
