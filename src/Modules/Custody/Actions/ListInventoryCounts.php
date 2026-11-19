<?php

declare(strict_types=1);

namespace Modules\Custody\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Modules\Custody\Enums\CountStatus;
use Modules\Custody\Models\DepartmentCustodyFollower;
use Modules\Custody\Models\InventoryCount;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;

/** Counts the user may see: all with inventory.manage / custody.view_all; else departments they manage or follow. */
final class ListInventoryCounts
{
    /** @return LengthAwarePaginator<int, InventoryCount> */
    public function handle(User $user, ?CountStatus $status, ?string $departmentId, int $perPage): LengthAwarePaginator
    {
        $query = InventoryCount::query()->with('department');

        if (! $user->can(Permission::InventoryManage->value) && ! $user->can(Permission::CustodyViewAll->value)) {
            $departments = [
                ...($user->employee?->managedDepartmentSubtreeIds() ?? []),
                ...DepartmentCustodyFollower::query()->where('employee_id', $user->employee_id)->pluck('department_id')->all(),
            ];

            $query->whereIn('department_id', $departments);
        }

        return $query
            ->when($status !== null, fn (Builder $q) => $q->where('status', $status))
            ->when($departmentId !== null, fn (Builder $q) => $q->where('department_id', $departmentId))
            ->orderByDesc('due_on')
            ->orderByDesc('created_at')
            ->paginate($perPage);
    }
}
