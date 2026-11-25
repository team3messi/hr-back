<?php

declare(strict_types=1);

namespace Modules\Custody\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Modules\Custody\Enums\CountStatus;
use Modules\Custody\Models\DepartmentCustodyFollower;
use Modules\Custody\Models\InventoryCount;
use Modules\Custody\Models\Room;
use Modules\Custody\Services\RoomAccess;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;

/** Counts the user may see: all with inventory.manage / custody.view_all / inventory.conduct (V38); else departments they manage or follow (room-less counts) and the rooms they see (R11). */
final class ListInventoryCounts
{
    /** @return LengthAwarePaginator<int, InventoryCount> */
    public function handle(User $user, ?CountStatus $status, ?string $departmentId, int $perPage): LengthAwarePaginator
    {
        $query = InventoryCount::query()->with(['department', 'room']);

        if (! $user->can(Permission::InventoryManage->value) && ! $user->can(Permission::CustodyViewAll->value)
            && ! $user->can(Permission::InventoryConduct->value)) {
            $departments = [
                ...($user->employee?->managedDepartmentSubtreeIds() ?? []),
                ...DepartmentCustodyFollower::query()->where('employee_id', $user->employee_id)->pluck('department_id')->all(),
            ];

            // R11: room counts only for those who see the room (the head of its exact department, its responsible).
            $rooms = app(RoomAccess::class)->scope(Room::query(), $user)->pluck('id')->all();
            $query->where(fn (Builder $q) => $q->where(fn (Builder $q) => $q->whereNull('room_id')->whereIn('department_id', $departments))
                ->orWhereIn('room_id', $rooms));
        }

        return $query
            ->when($status !== null, fn (Builder $q) => $q->where('status', $status))
            ->when($departmentId !== null, fn (Builder $q) => $q->where('department_id', $departmentId))
            ->orderByDesc('due_on')
            ->orderByDesc('created_at')
            ->paginate($perPage);
    }
}
