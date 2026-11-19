<?php

declare(strict_types=1);

namespace Modules\Calendar\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Modules\Calendar\Enums\AssignmentScope;
use Modules\Calendar\Models\ScheduleAssignment;

final class ListScheduleAssignments
{
    /** @return LengthAwarePaginator<int, ScheduleAssignment> */
    public function handle(
        ?AssignmentScope $scope,
        ?string $departmentId,
        ?string $employeeId,
        ?string $scheduleId,
        ?string $activeOn,
        int $perPage,
    ): LengthAwarePaginator {
        $query = ScheduleAssignment::query()->with(['schedule', 'department', 'employee']);

        if ($scope !== null) {
            $query->where('scope', $scope);
        }

        if ($departmentId !== null) {
            $query->where('department_id', $departmentId);
        }

        if ($employeeId !== null) {
            $query->where('employee_id', $employeeId);
        }

        if ($scheduleId !== null) {
            $query->where('work_schedule_id', $scheduleId);
        }

        if ($activeOn !== null) {
            $query->coveringDate($activeOn);
        }

        return $query->orderByDesc('effective_from')->paginate($perPage);
    }
}
