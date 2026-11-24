<?php

declare(strict_types=1);

namespace Modules\Complaints\Actions;

use Illuminate\Database\Eloquent\Builder;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Organization\Models\Department;

/**
 * The accused picker: active employees (name, number, department only) and active departments, filtered by a
 * search term. Nothing else about anyone is exposed. The complainant themselves is left out, and so are the CEO and
 * the departments the CEO manages (V30: they can't be named).
 */
final class ListAccusedOptions
{
    public const int LIMIT = 30;

    /** @return array{employees: list<Employee>, departments: list<Department>} */
    public function handle(?string $search, ?string $excludeEmployeeId): array
    {
        $term = $search === null || trim($search) === '' ? null : '%'.addcslashes(trim($search), '%_\\').'%';

        $employees = Employee::query()
            ->with('department')
            ->where('status', EmployeeStatus::Active->value)
            ->when($excludeEmployeeId !== null, fn (Builder $q) => $q->whereKeyNot($excludeEmployeeId))
            ->whereDoesntHave('user.roles', fn (Builder $roles) => $roles->where('name', Role::Ceo->value))
            ->when($term !== null, fn (Builder $q) => $q->where(fn (Builder $match) => $match
                ->where('full_name_ar', 'ilike', $term)
                ->orWhere('full_name_en', 'ilike', $term)
                ->orWhere('employee_number', 'ilike', $term)))
            ->orderBy('full_name_ar')
            ->limit(self::LIMIT)
            ->get();

        $departments = Department::query()
            ->where('is_active', true)
            ->whereDoesntHave('manager.user.roles', fn (Builder $roles) => $roles->where('name', Role::Ceo->value))
            ->when($term !== null, fn (Builder $q) => $q->where(fn (Builder $match) => $match
                ->where('name_ar', 'ilike', $term)
                ->orWhere('name_en', 'ilike', $term)
                ->orWhere('code', 'ilike', $term)))
            ->orderBy('name_ar')
            ->limit(self::LIMIT)
            ->get();

        return ['employees' => array_values($employees->all()), 'departments' => array_values($departments->all())];
    }
}
