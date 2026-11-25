<?php

declare(strict_types=1);

namespace Modules\Custody\Policies;

use Modules\Custody\Enums\HolderType;
use Modules\Custody\Models\CustodyRecord;
use Modules\Custody\Models\DepartmentCustodyFollower;
use Modules\Custody\Models\InventoryCount;
use Modules\Custody\Models\Room;
use Modules\Custody\Services\RoomAccess;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;
use Modules\Shared\Services\OwnRecordGuard;

/**
 * Custody access (K7–K11), registered as named abilities by CustodyRegistrar:
 *  - an employee's custody: the employee, their managers (subtree), custody.view_all (administration, hr, storekeeper);
 *  - a department's shared custody: its managers (subtree), its follow-up person, custody.view_all;
 *  - returns / transfers: custody.manage (storekeeper); write-offs and damaged-return decisions: custody.write_off
 *    (administration); count schedules: inventory.manage; counts: inventory.conduct (any), followers / heads / room responsibles (their own) (V38) (administration);
 *  - counting: the department's follow-up person or its managers; a room count (R6, R11): seen by the room's viewers
 *    (RoomAccess), filled and signed by the room's responsible; V38: `inventory.conduct` sees, opens, fills and submits
 *    any count (room or department); termination checks: employees.manage or view_all.
 */
final class CustodyPolicy
{
    public const string VIEW_EMPLOYEE = 'custody.view-employee';

    public const string VIEW_DEPARTMENT = 'custody.view-department';

    public const string APPOINT_FOLLOWER = 'custody.appoint-follower';

    public const string VIEW_COUNT = 'custody.view-count';

    public const string FILL_COUNT = 'custody.fill-count';

    public const string TERMINATION_CHECKS = 'custody.termination-checks';

    public const string VIEW_RECORD = 'custody.view-record';

    public const string LIST_ALL = 'custody.list-all';

    public const string LIST_RETURNS = 'custody.list-returns';

    public function viewEmployee(User $user, Employee $employee): bool
    {
        return $user->employee_id === $employee->id
            || $user->can(Permission::CustodyViewAll->value)
            || ($user->employee?->isManagerOf($employee) ?? false);
    }

    public function viewDepartment(User $user, Department $department): bool
    {
        return $user->can(Permission::CustodyViewAll->value)
            || $this->managesOrFollows($user, $department->id);
    }

    /** One custody record: its holder's custody visibility (personal → viewEmployee, shared → viewDepartment). */
    public function viewRecord(User $user, CustodyRecord $record): bool
    {
        if ($user->can(Permission::CustodyViewAll->value)) {
            return true;
        }

        return $record->holder_type === HolderType::Employee
            ? $record->holderEmployee instanceof Employee && $this->viewEmployee($user, $record->holderEmployee)
            : $record->holder_department_id !== null && $this->managesOrFollows($user, $record->holder_department_id);
    }

    /** Every custody record (custody.view_all: administration, hr, storekeeper). */
    public function listAll(User $user): bool
    {
        return $user->can(Permission::CustodyViewAll->value);
    }

    /** Custody returns, e.g. damaged returns awaiting a decision (custody.write_off or custody.view_all). */
    public function listReturns(User $user): bool
    {
        return $user->can(Permission::CustodyWriteOff->value) || $user->can(Permission::CustodyViewAll->value);
    }

    public function appointFollower(User $user, Department $department): bool
    {
        return $user->can(Permission::InventoryManage->value)
            || in_array($department->id, $user->employee?->managedDepartmentSubtreeIds() ?? [], true);
    }

    public function viewCount(User $user, InventoryCount $count): bool
    {
        if ($count->room_id !== null) {
            return $this->viewRoomCount($user, $count);
        }

        return $user->can(Permission::InventoryManage->value)
            || $user->can(Permission::CustodyViewAll->value)
            || $user->can(Permission::InventoryConduct->value)
            || $this->managesOrFollows($user, $count->department_id);
    }

    public function fillCount(User $user, InventoryCount $count): bool
    {
        // V38: a conductor counts any room or department; the follower / heads / room responsible keep their own.
        if ($user->can(Permission::InventoryConduct->value)) {
            return true;
        }

        if ($count->room_id !== null) {
            return $this->isRoomResponsible($user, $count);
        }

        return $this->managesOrFollows($user, $count->department_id);
    }

    /** R11: a room count is seen by those who see the room (HR, storekeeper, its department's head, its responsible); V38: and conductors. */
    public function viewRoomCount(User $user, InventoryCount $count): bool
    {
        if ($user->can(Permission::InventoryConduct->value)) {
            return true;
        }

        $room = $count->room;

        return $room instanceof Room && app(RoomAccess::class)->mayView($user, $room);
    }

    /** R6: a room count is filled and signed by the room's responsible only (an active employee). */
    public function isRoomResponsible(User $user, InventoryCount $count): bool
    {
        $room = $count->room;

        return $room instanceof Room && $user->employee_id !== null && $user->employee?->isActive() === true
            && OwnRecordGuard::same($room->responsibleEmployeeId(), $user->employee_id);
    }

    public function terminationChecks(User $user): bool
    {
        return $user->can(Permission::EmployeesManage->value) || $user->can(Permission::CustodyViewAll->value);
    }

    private function managesOrFollows(User $user, string $departmentId): bool
    {
        if ($user->employee_id === null) {
            return false;
        }

        return in_array($departmentId, $user->employee?->managedDepartmentSubtreeIds() ?? [], true)
            || ($user->employee?->isActive() === true
                && DepartmentCustodyFollower::query()->where('department_id', $departmentId)->where('employee_id', $user->employee_id)->exists());
    }
}
