<?php

declare(strict_types=1);

namespace Modules\Employees\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;

/**
 * B2-2: ACTIVE employees for a picker, by name. Search covers the name (Arabic / English) and the employee number only,
 * never a field the picker doesn't show (no email / phone / national-id oracle). `team`: only the viewer's managed
 * subtree(s) (nobody for a viewer who manages nothing).
 */
final readonly class ListEmployeeOptions
{
    /** @return LengthAwarePaginator<int, Employee> */
    public function handle(User $viewer, ?string $search, bool $team, int $perPage): LengthAwarePaginator
    {
        $like = $search === null ? null : '%'.addcslashes($search, '\\%_').'%';

        return Employee::query()
            ->where('status', EmployeeStatus::Active)
            ->when($team, fn (Builder $q) => $q->whereIn('department_id', $viewer->employee?->managedDepartmentSubtreeIds() ?? []))
            ->when($like !== null, fn (Builder $q) => $q->where(fn (Builder $w) => $w
                ->where('full_name_ar', 'ilike', $like)
                ->orWhere('full_name_en', 'ilike', $like)
                ->orWhere('employee_number', 'ilike', $like)))
            ->orderBy('full_name_ar')
            ->orderBy('id')
            ->paginate($perPage, ['id', 'employee_number', 'full_name_ar', 'full_name_en']);
    }
}
