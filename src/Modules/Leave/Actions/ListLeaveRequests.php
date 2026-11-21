<?php

declare(strict_types=1);

namespace Modules\Leave\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Leave\Enums\LeaveRequestStatus;
use Modules\Leave\Models\LeaveRequest;
use Modules\Organization\Models\Department;

/**
 * Leave requests the viewer may see: leave.view_all sees all; others see their own, those they submitted
 * (on behalf) and those of employees in the departments they manage (subtree). Newest first.
 */
final class ListLeaveRequests
{
    /** @return LengthAwarePaginator<int, LeaveRequest> */
    public function handle(
        User $viewer,
        ?string $employeeId,
        ?string $departmentId,
        ?LeaveRequestStatus $status,
        ?string $leaveTypeId,
        ?string $from,
        ?string $to,
        int $perPage,
    ): LengthAwarePaginator {
        $query = LeaveRequest::query()->with(['employee.department', 'leaveType', 'attachments', 'approvalInstance.steps']);

        if (! $viewer->can(Permission::LeaveViewAll->value)) {
            $managed = $viewer->employee?->managedDepartmentSubtreeIds() ?? [];

            $query->where(fn (Builder $q) => $q
                // No employee record (system admin): an empty IN instead of '' (an invalid uuid → 500).
                ->whereIn('employee_id', $viewer->employee_id === null ? [] : [$viewer->employee_id])
                ->orWhere('submitted_by_user_id', $viewer->id)
                ->orWhereHas('employee', fn (Builder $e) => $e->whereIn('department_id', $managed)));
        }

        if ($employeeId !== null) {
            $query->where('employee_id', $employeeId);
        }

        if ($departmentId !== null) {
            $query->whereHas('employee', fn (Builder $e) => $e->whereIn('department_id', Department::subtreeIdsOf([$departmentId])));
        }

        if ($status !== null) {
            $query->where('status', $status);
        }

        if ($leaveTypeId !== null) {
            $query->where('leave_type_id', $leaveTypeId);
        }

        // Requests overlapping [from, to].
        if ($from !== null) {
            $query->whereDate('ends_on', '>=', $from);
        }

        if ($to !== null) {
            $query->whereDate('starts_on', '<=', $to);
        }

        return $query->orderByDesc('starts_on')->orderByDesc('created_at')->paginate($perPage);
    }
}
