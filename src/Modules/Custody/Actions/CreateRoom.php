<?php

declare(strict_types=1);

namespace Modules\Custody\Actions;

use Illuminate\Support\Facades\DB;
use Modules\Custody\Models\Room;
use Modules\Custody\Services\RoomMembers;
use Modules\Custody\Services\RoomRules;
use Modules\Shared\Services\OwnRecordGuard;

/** R1: HR creates a room (audited through the model). */
final readonly class CreateRoom
{
    public function __construct(private RoomRules $rules, private RoomMembers $members) {}

    /** @param  array<string, mixed>  $data validated */
    public function handle(array $data): Room
    {
        $department = OwnRecordGuard::canonical(is_string($data['department_id'] ?? null) ? $data['department_id'] : '');
        $general = (bool) ($data['general'] ?? false);

        $this->rules->check($department, $general);

        $memberIds = is_array($data['member_ids'] ?? null) ? array_values(array_filter($data['member_ids'], is_string(...))) : [];
        unset($data['member_ids']);

        // refresh(): the database defaults (is_active = true when not sent) belong in the answer.
        return DB::transaction(function () use ($data, $department, $general, $memberIds): Room {
            $room = Room::query()->create([
                ...$data,
                'department_id' => $department,
                'general' => $general,
            ])->refresh();

            if ($memberIds !== []) {
                $this->members->sync($room, $memberIds);
            }

            return $room;
        });
    }
}
