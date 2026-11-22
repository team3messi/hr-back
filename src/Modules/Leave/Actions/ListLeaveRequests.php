<?php

declare(strict_types=1);

namespace Modules\Leave\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Modules\Employees\Enums\EmploymentType;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Leave\Enums\LeaveRequestStatus;
use Modules\Leave\Models\LeaveRequest;
use Modules\Leave\Models\LeaveType;
use Modules\Organization\Models\Department;

/**
 * Leave requests the viewer may see: leave.view_all sees all; others see their own, those they submitted
 * (on behalf) and those of employees in the departments they manage (subtree). Newest first. Restricted types
 * show as "leave" to all but the employee and leave.view_all, and can't be filtered on by others (H-17).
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
        ?EmploymentType $employmentType = null,
    ): LengthAwarePaginator {
        $query = LeaveRequest::query()->with(['employee.department', 'leaveType', 'attachments', 'approvalInstance.steps']);
        $seesAll = $viewer->can(Permission::LeaveViewAll->value);

        if (! $seesAll) {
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

        if ($employmentType !== null) {
            $query->whereHas('employee', fn (Builder $e) => $e->where('employment_type', $employmentType));
        }

        if ($status !== null) {
            $query->where('status', $status);
        }

        if ($leaveTypeId !== null) {
            $query->where('leave_type_id', $leaveTypeId);

            // H-17: a restricted (medical) type filter never isolates other people's leave for a viewer who sees
            // that type only on their own requests (managers): it matches their own requests only.
            if (! $seesAll && LeaveType::query()->whereKey($leaveTypeId)->where('attachment_restricted', true)->exists()) {
                $query->whereIn('employee_id', $viewer->employee_id === null ? [] : [$viewer->employee_id]);
            }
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
