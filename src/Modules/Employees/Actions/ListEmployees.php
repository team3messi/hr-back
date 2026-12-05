<?php

declare(strict_types=1);

namespace Modules\Employees\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Enums\EmploymentType;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Performance\Services\PerformanceFlags;

/**
 * Employee list, scoped to what the viewer may see: everyone with `employees.view_all`,
 * otherwise only the employees in the viewer's managed departments' subtrees.
 */
final class ListEmployees
{
    /**
     * @param  array{department_id: ?string, status: ?EmployeeStatus, employment_type: ?EmploymentType, search: ?string, sort: ?string, salary_min: ?string, salary_max: ?string}  $filters
     * @return LengthAwarePaginator<int, Employee>
     */
    public function handle(User $viewer, array $filters, int $perPage): LengthAwarePaginator
    {
        $query = Employee::query()->with(['department', 'jobTitle', 'room']);

        // F6: the salary columns are loaded / used only for salary viewers (the request refuses the rest).
        $financial = $viewer->can(Permission::EmployeesViewFinancial->value);
        if ($financial) {
            $query->with('activeContract');
        }

        if (! $viewer->can(Permission::EmployeesViewAll->value)) {
            $query->whereIn('department_id', $viewer->employee?->managedDepartmentSubtreeIds() ?? []);
        }

        $page = $query
            ->when($filters['department_id'], fn (Builder $q, string $id) => $q->where('department_id', $id))
            ->when($filters['status'], fn (Builder $q, EmployeeStatus $status) => $q->where('status', $status))
            ->when($filters['employment_type'], fn (Builder $q, EmploymentType $type) => $q->where('employment_type', $type->value))
            ->when($filters['search'], function (Builder $q, string $search): void {
                $pattern = '%'.addcslashes($search, '\\%_').'%';
                $q->where(fn (Builder $inner) => $inner
                    ->where('full_name_ar', 'ilike', $pattern)
                    ->orWhere('full_name_en', 'ilike', $pattern)
                    ->orWhere('employee_number', 'ilike', $pattern));
            })
            ->when($financial && $filters['salary_min'] !== null, fn (Builder $q) => $q->whereIn('id', $this->activeContracts()->where('salary', '>=', $filters['salary_min'])->select('employee_id')))
            ->when($financial && $filters['salary_max'] !== null, fn (Builder $q) => $q->whereIn('id', $this->activeContracts()->where('salary', '<=', $filters['salary_max'])->select('employee_id')))
            ->when($financial && $filters['sort'] !== null, fn (Builder $q) => $q
                // Employees without an active salary come last in both directions.
                ->orderByDesc($this->activeSalary()->selectRaw('count(*)'))
                ->orderBy($this->activeSalary()->orderByDesc('starts_on')->limit(1)->select('salary'), $filters['sort'] === '-salary' ? 'desc' : 'asc'))
            ->orderBy('employee_number')
            ->paginate($perPage);

        // V46: the page's performance indicators in one query (the resource reads them).
        /** @var list<string> $ids */
        $ids = $page->getCollection()->pluck('id')->values()->all();
        app(PerformanceFlags::class)->preload($ids);

        return $page;
    }

    /** F6: the outer employee's contract in force today that carries a salary. */
    private function activeSalary(): QueryBuilder
    {
        return $this->activeContracts()->whereColumn('contracts.employee_id', 'employees.id')->whereNotNull('salary');
    }

    /** F6: the contracts in force today (not deleted). */
    private function activeContracts(): QueryBuilder
    {
        $today = now()->toDateString();

        return DB::table('contracts')
            ->whereNull('deleted_at')
            ->whereDate('starts_on', '<=', $today)
            ->where(fn (QueryBuilder $q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', $today));
    }
}
