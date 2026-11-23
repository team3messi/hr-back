<?php

declare(strict_types=1);

namespace Modules\Custody\Actions;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Custody\Enums\CustodyStatus;
use Modules\Custody\Models\CustodyRecord;
use Modules\Custody\Models\Room;
use Modules\Custody\Services\RoomAccess;
use Modules\Custody\Services\RoomRules;
use Modules\Identity\Models\User;
use Modules\Shared\Services\OwnRecordGuard;

/**
 * R1 / R2: HR edits any field; the head of the room's department changes ONLY the responsible (other keys ignored).
 * The final state is re-checked (RoomRules); the department cannot change while the room holds open custody.
 * Audited through the model.
 */
final readonly class UpdateRoom
{
    public function __construct(private RoomAccess $access, private RoomRules $rules) {}

    /** @param  array<string, mixed>  $data validated */
    public function handle(User $user, Room $room, array $data): Room
    {
        $changes = $this->access->mayManage($user) ? $data : Arr::only($data, ['responsible_employee_id']);

        foreach (['department_id', 'responsible_employee_id'] as $key) {
            if (is_string($changes[$key] ?? null)) {
                $changes[$key] = OwnRecordGuard::canonical($changes[$key]);
            }
        }

        return DB::transaction(function () use ($room, $changes): Room {
            $locked = Room::query()->whereKey($room->id)->lockForUpdate()->firstOrFail();
            $locked->fill($changes);

            $department = $locked->department_id;
            $this->rules->check($department, $locked->general, $locked->responsible_employee_id);

            if ($locked->isDirty('department_id') && CustodyRecord::query()->where('room_id', $locked->id)->where('status', CustodyStatus::Open)->exists()) {
                throw ValidationException::withMessages(['department_id' => __('custody.rooms.department_has_custody')]);
            }

            $locked->save();

            return $locked;
        });
    }
}
