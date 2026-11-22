<?php

declare(strict_types=1);

namespace Modules\Leave\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Enums\EmploymentType;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Leave\Services\Balance;
use Modules\Organization\Models\Department;

/**
 * Team balances (D4): active employees with their balances at the date. leave.view_all sees everyone;
 * a department manager only their subtree (never themselves). department_id narrows to that
 * department and its sub-departments.
 */
final readonly class ListTeamBalances
{
    public function __construct(private ListEmployeeBalances $balances) {}

    /** @return LengthAwarePaginator<int, array{employee: Employee, balances: list<Balance>}> */
    public function handle(User $viewer, ?string $departmentId, CarbonImmutable $at, int $perPage, ?EmploymentType $employmentType = null): LengthAwarePaginator
    {
        $query = Employee::query()
            ->with('department')
            ->where('status', EmployeeStatus::Active)
            ->orderBy('employee_number');

        if (! $viewer->can(Permission::LeaveViewAll->value)) {
            // Never compare a uuid column with '' (an account without an employee record: PostgreSQL rejects it).
            $query->whereIn('department_id', $viewer->employee?->managedDepartmentSubtreeIds() ?? [])
                ->when($viewer->employee_id !== null, fn (Builder $q) => $q->whereKeyNot($viewer->employee_id));
        }

        if ($departmentId !== null) {
            $query->whereIn('department_id', Department::subtreeIdsOf([$departmentId]));
        }

        if ($employmentType !== null) {
            $query->where('employment_type', $employmentType);
        }

        $page = $query->paginate($perPage);

        return $page->through(fn (Employee $employee): array => [
            'employee' => $employee,
            'balances' => $this->balances->handle($employee, $at, $viewer),
        ]);
    }
}
