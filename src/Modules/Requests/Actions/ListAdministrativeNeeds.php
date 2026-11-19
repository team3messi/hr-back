<?php

declare(strict_types=1);

namespace Modules\Requests\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Requests\Enums\AdministrativeNeedStatus;
use Modules\Requests\Models\AdministrativeNeed;

/**
 * Administrative needs the user may see, newest first: all with requests.view_all; otherwise their own,
 * those they submitted, and those of employees in a department they currently manage (subtree).
 * Pending approvals of other people are in the approval inbox.
 */
final class ListAdministrativeNeeds
{
    /** @return LengthAwarePaginator<int, AdministrativeNeed> */
    public function handle(User $user, ?AdministrativeNeedStatus $status, ?string $employeeId, bool $mineOnly, int $perPage): LengthAwarePaginator
    {
        $query = AdministrativeNeed::query()->with(['employee', 'submittedBy', 'attachments', 'approvalInstance.steps']);

        if ($mineOnly) {
            $query->where('employee_id', $user->employee_id);
        } elseif (! $user->can(Permission::RequestsViewAll->value)) {
            $managed = $user->employee?->managedDepartmentSubtreeIds() ?? [];

            $query->where(fn (Builder $visible) => $visible
                ->where('employee_id', $user->employee_id)
                ->orWhere('submitted_by_user_id', $user->id)
                ->orWhereIn('employee_id', Employee::query()->withTrashed()->select('id')
                    ->whereIn('department_id', $managed)
                    ->when($user->employee_id !== null, fn (Builder $q) => $q->whereKeyNot($user->employee_id))));
        }

        return $query
            ->when($status !== null, fn (Builder $q) => $q->where('status', $status))
            ->when($employeeId !== null, fn (Builder $q) => $q->where('employee_id', $employeeId))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage);
    }
}
