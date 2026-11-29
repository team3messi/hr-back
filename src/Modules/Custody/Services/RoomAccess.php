<?php

declare(strict_types=1);

namespace Modules\Custody\Services;

use Illuminate\Database\Eloquent\Builder;
use Modules\Custody\Models\Room;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;
use Modules\Shared\Services\OwnRecordGuard;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Who sees and edits rooms (RM-R1, RM-R2, RM-R11):
 *  - see a room, its custody and its counts: `custody.view_all` (HR, storekeeper) and the head of the room's EXACT
 *    department. Everyone else: 404, the same as an unknown id. Employees see no rooms;
 *  - create / edit: `inventory.manage` (HR).
 */
final class RoomAccess
{
    public function mayView(User $user, Room $room): bool
    {
        if ($user->can(Permission::CustodyViewAll->value)) {
            return true;
        }

        $own = $user->employee_id;

        if ($own === null) {
            return false;
        }

        return $this->heads($user, $room);
    }

    /** 404 unless $user may see $room (M-1). */
    public function ensureVisible(User $user, Room $room): void
    {
        if (! $this->mayView($user, $room)) {
            throw new NotFoundHttpException;
        }
    }

    /** HR: create rooms, edit every field. */
    public function mayManage(User $user): bool
    {
        return $user->can(Permission::InventoryManage->value);
    }

    /** Heads the room's EXACT department (not a parent department). */
    public function heads(User $user, Room $room): bool
    {
        if ($user->employee_id === null) {
            return false;
        }

        $manager = $room->relationLoaded('department')
            ? $room->department->manager_employee_id
            : Department::query()->whereKey($room->department_id)->value('manager_employee_id');

        return OwnRecordGuard::same(is_string($manager) ? $manager : null, $user->employee_id);
    }

    /**
     * The rooms $user may see, scoped FIRST (filters only narrow afterwards).
     *
     * @param  Builder<Room>  $query
     * @return Builder<Room>
     */
    public function scope(Builder $query, User $user): Builder
    {
        if ($user->can(Permission::CustodyViewAll->value)) {
            return $query;
        }

        $own = $user->employee_id;

        if ($own === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereIn('department_id', Department::query()->select('id')->where('manager_employee_id', $own));
    }
}
