<?php

declare(strict_types=1);

namespace Modules\Custody\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Custody\Enums\CustodyStatus;
use Modules\Custody\Models\CustodyRecord;
use Modules\Custody\Models\Room;
use Modules\Custody\Services\RoomAccess;
use Modules\Custody\Services\RoomMembers;
use Modules\Custody\Services\RoomRules;
use Modules\Identity\Models\User;
use Modules\Shared\Services\OwnRecordGuard;

/**
 * R1: HR edits any field.
 * The final state is re-checked (RoomRules); the department cannot change while the room holds open custody.
 * Audited through the model.
 */
final readonly class UpdateRoom
{
    public function __construct(private RoomAccess $access, private RoomRules $rules, private RoomMembers $members) {}

    /** @param  array<string, mixed>  $data validated */
    public function handle(User $user, Room $room, array $data): Room
    {
        $changes = $this->access->mayManage($user) ? $data : [];
        $memberIds = array_key_exists('member_ids', $changes) && is_array($changes['member_ids']) ? array_values(array_filter($changes['member_ids'], is_string(...))) : null;
        unset($changes['member_ids']);

        if (is_string($changes['department_id'] ?? null)) {
            $changes['department_id'] = OwnRecordGuard::canonical($changes['department_id']);
        }

        return DB::transaction(function () use ($room, $changes, $memberIds): Room {
            $locked = Room::query()->whereKey($room->id)->lockForUpdate()->firstOrFail();
            $locked->fill($changes);

            $department = $locked->department_id;
            $this->rules->check($department, $locked->general);

            if ($locked->isDirty('department_id') && CustodyRecord::query()->where('room_id', $locked->id)->where('status', CustodyStatus::Open)->exists()) {
                throw ValidationException::withMessages(['department_id' => __('custody.rooms.department_has_custody')]);
            }

            $locked->save();

            if ($memberIds !== null) {
                $this->members->sync($locked, $memberIds);
            }

            return $locked;
        });
    }
}
