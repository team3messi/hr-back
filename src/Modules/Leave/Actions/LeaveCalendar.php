<?php

declare(strict_types=1);

namespace Modules\Leave\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Leave\Enums\LeaveRequestStatus;
use Modules\Leave\Models\LeaveRequest;
use Modules\Leave\Models\LeaveRequestDay;
use Modules\Organization\Models\Department;

/**
 * Leave calendar (D4, E8): pending, approved and completed leave with active days in [from, to]. Department
 * managers see their subtree without themselves, HR and
 * Administration (leave.view_all) everyone; department_id narrows to that department's subtree. Managers see
 * "on leave" WITHOUT the type for restricted (sick, maternity) types.
 */
final class LeaveCalendar
{
    /** @return list<array<string, mixed>> */
    public function handle(User $viewer, CarbonImmutable $from, CarbonImmutable $to, ?string $departmentId): array
    {
        $seesAll = $viewer->can(Permission::LeaveViewAll->value);

        $query = LeaveRequest::query()
            ->with(['employee.department', 'leaveType', 'days' => fn ($q) => $q
                ->where('is_active', true)
                ->whereDate('date', '>=', $from->toDateString())
                ->whereDate('date', '<=', $to->toDateString())])
            ->whereIn('status', [LeaveRequestStatus::Pending, LeaveRequestStatus::Approved, LeaveRequestStatus::Completed])
            ->whereHas('days', fn (Builder $q) => $q
                ->where('is_active', true)
                ->whereDate('date', '>=', $from->toDateString())
                ->whereDate('date', '<=', $to->toDateString()));

        if (! $seesAll) {
            $query->whereHas('employee', fn (Builder $e) => $e->whereIn('department_id', $viewer->employee?->managedDepartmentSubtreeIds() ?? []))
                // Never compare a uuid column with '' (an account without an employee record: PostgreSQL rejects it).
                ->when($viewer->employee_id !== null, fn (Builder $q) => $q->where('employee_id', '!=', $viewer->employee_id));
        }

        if ($departmentId !== null) {
            $query->whereHas('employee', fn (Builder $e) => $e->whereIn('department_id', Department::subtreeIdsOf([$departmentId])));
        }

        return array_values($query->orderBy('starts_on')->get()->map(function (LeaveRequest $request) use ($seesAll): array {
            $hideType = ! $seesAll && $request->leaveType->attachment_restricted;

            return [
                'id' => $request->id,
                'employee' => [
                    'id' => $request->employee->id,
                    'employee_number' => $request->employee->employee_number,
                    'name' => $request->employee->translatedName(),
                    'department' => ['id' => $request->employee->department->id, 'name' => $request->employee->department->name],
                ],
                /** null for managers on restricted types (E8): shown as "on leave". */
                'leave_type' => $hideType ? null : [
                    'id' => $request->leaveType->id,
                    'code' => $request->leaveType->code,
                    'name' => $request->leaveType->name,
                ],
                'status' => $request->status,
                'starts_on' => $request->starts_on->toDateString(),
                'ends_on' => $request->ends_on->toDateString(),
                'day_part' => $request->day_part,
                'starts_at' => $request->starts_at === null ? null : substr($request->starts_at, 0, 5),
                'ends_at' => $request->ends_at === null ? null : substr($request->ends_at, 0, 5),
                'days' => $request->days->map(fn (LeaveRequestDay $day): array => [
                    'date' => $day->date->toDateString(),
                    'part' => $day->part,
                ])->values()->all(),
            ];
        })->all());
    }
}
