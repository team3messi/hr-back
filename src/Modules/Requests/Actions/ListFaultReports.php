<?php

declare(strict_types=1);

namespace Modules\Requests\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Requests\Enums\FaultStatus;
use Modules\Requests\Models\FaultReport;

/**
 * Fault reports the user may see, newest first: all of them with fault_reports.manage; otherwise their own
 * reports plus those recorded for a department they currently manage (subtree, E11).
 */
final class ListFaultReports
{
    /** @return LengthAwarePaginator<int, FaultReport> */
    public function handle(User $user, ?FaultStatus $status, ?string $departmentId, bool $mineOnly, int $perPage): LengthAwarePaginator
    {
        $query = FaultReport::query()->with(['reporter', 'department', 'attachments']);

        if ($mineOnly) {
            $query->where('reporter_employee_id', $user->employee_id);
        } elseif (! $user->can(Permission::FaultReportsManage->value)) {
            $managed = $user->employee?->managedDepartmentSubtreeIds() ?? [];

            $query->where(fn (Builder $visible) => $visible
                ->where('reporter_employee_id', $user->employee_id)
                ->orWhereIn('department_id', $managed));
        }

        return $query
            ->when($status !== null, fn (Builder $q) => $q->where('status', $status))
            ->when($departmentId !== null, fn (Builder $q) => $q->where('department_id', $departmentId))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage);
    }
}
