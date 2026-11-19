<?php

declare(strict_types=1);

namespace Modules\Employees\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Enums\EmploymentType;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;

/**
 * Employee list, scoped to what the viewer may see: everyone with `employees.view_all`,
 * otherwise only the employees in the viewer's managed departments' subtrees.
 */
final class ListEmployees
{
    /**
     * @param  array{department_id: ?string, status: ?EmployeeStatus, employment_type: ?EmploymentType, search: ?string}  $filters
     * @return LengthAwarePaginator<int, Employee>
     */
    public function handle(User $viewer, array $filters, int $perPage): LengthAwarePaginator
    {
        $query = Employee::query()->with(['department', 'jobTitle']);

        if (! $viewer->can(Permission::EmployeesViewAll->value)) {
            $query->whereIn('department_id', $viewer->employee?->managedDepartmentSubtreeIds() ?? []);
        }

        return $query
            ->when($filters['department_id'], fn (Builder $q, string $id) => $q->where('department_id', $id))
            ->when($filters['status'], fn (Builder $q, EmployeeStatus $status) => $q->where('status', $status))
            ->when($filters['employment_type'], fn (Builder $q, EmploymentType $type) => $q->where('employment_type', $type))
            ->when($filters['search'], function (Builder $q, string $search): void {
                $pattern = '%'.addcslashes($search, '\\%_').'%';
                $q->where(fn (Builder $inner) => $inner
                    ->where('full_name_ar', 'ilike', $pattern)
                    ->orWhere('full_name_en', 'ilike', $pattern)
                    ->orWhere('employee_number', 'ilike', $pattern));
            })
            ->orderBy('employee_number')
            ->paginate($perPage);
    }
}
