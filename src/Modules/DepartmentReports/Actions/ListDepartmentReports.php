<?php

declare(strict_types=1);

namespace Modules\DepartmentReports\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Modules\DepartmentReports\Models\DepartmentReport;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;

/** Reports the viewer may see (view_all: all; managers: their departments' subtree), newest cycle first. */
final class ListDepartmentReports
{
    /** @return LengthAwarePaginator<int, DepartmentReport> */
    public function handle(User $viewer, ?string $cycleId, ?string $departmentId, ?string $status, int $perPage): LengthAwarePaginator
    {
        return DepartmentReport::query()
            ->with(['department', 'cycle'])
            ->when(! $viewer->can(Permission::DepartmentReportsViewAll->value), fn ($q) => $q->whereIn('department_id', $viewer->employee?->managedDepartmentSubtreeIds() ?? []))
            ->when($cycleId !== null, fn ($q) => $q->where('cycle_id', $cycleId))
            ->when($departmentId !== null, fn ($q) => $q->where('department_id', $departmentId))
            ->when($status !== null, fn ($q) => $q->where('status', $status))
            ->join('performance_cycles', 'performance_cycles.id', '=', 'department_reports.cycle_id')
            ->orderByDesc('performance_cycles.year')->orderByDesc('performance_cycles.month')
            ->select('department_reports.*')
            ->paginate($perPage);
    }
}
