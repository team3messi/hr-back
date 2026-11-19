<?php

declare(strict_types=1);

namespace Modules\Attendance\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Modules\Attendance\Enums\CorrectionStatus;
use Modules\Attendance\Models\FingerprintCorrection;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;

/**
 * Corrections the user may see, newest date first: all with attendance.view_all; otherwise their own, those they
 * submitted, and those of employees in departments they currently manage (subtree). Pending decisions of other
 * people are in the approval inbox.
 */
final class ListFingerprintCorrections
{
    /** @return LengthAwarePaginator<int, FingerprintCorrection> */
    public function handle(User $user, ?CorrectionStatus $status, ?string $employeeId, bool $mineOnly, int $perPage): LengthAwarePaginator
    {
        $query = FingerprintCorrection::query()->with(['employee', 'submittedBy', 'approvalInstance.steps']);

        if ($mineOnly) {
            $query->where('employee_id', $user->employee_id);
        } elseif (! $user->can(Permission::AttendanceViewAll->value)) {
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
            ->orderByDesc('date')
            ->orderByDesc('created_at')
            ->paginate($perPage);
    }
}
