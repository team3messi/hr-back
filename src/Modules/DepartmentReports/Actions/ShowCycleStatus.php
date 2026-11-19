<?php

declare(strict_types=1);

namespace Modules\DepartmentReports\Actions;

use Illuminate\Database\Eloquent\Collection;
use Modules\DepartmentReports\Models\DepartmentCycle;
use Modules\Performance\Models\PerformanceCycle;

/** Per-department status of a cycle: evaluations x/y, report, complete, Late (the review report, M1/M8). */
final class ShowCycleStatus
{
    /** @return Collection<int, DepartmentCycle> */
    public function handle(PerformanceCycle $cycle): Collection
    {
        return DepartmentCycle::query()
            ->with(['department', 'manager'])
            ->where('cycle_id', $cycle->id)
            ->join('departments', 'departments.id', '=', 'department_cycles.department_id')
            ->orderBy('departments.code')
            ->select('department_cycles.*')
            ->get();
    }
}
