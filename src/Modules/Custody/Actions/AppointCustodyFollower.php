<?php

declare(strict_types=1);

namespace Modules\Custody\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Custody\Models\DepartmentCustodyFollower;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;

/**
 * The department manager appoints (or replaces) the department's custody follow-up person (K7): one at a time, an
 * active employee of that department. Audited (the follower model is Auditable).
 */
final class AppointCustodyFollower
{
    public function handle(Department $department, Employee $employee, User $by): DepartmentCustodyFollower
    {
        if (! $employee->isActive() || $employee->department_id !== $department->id) {
            throw ValidationException::withMessages(['employee_id' => __('custody.follower_not_in_department')]);
        }

        return DB::transaction(function () use ($department, $employee, $by): DepartmentCustodyFollower {
            $follower = DepartmentCustodyFollower::query()->lockForUpdate()->firstOrNew(['department_id' => $department->id]);
            $follower->fill(['employee_id' => $employee->id, 'appointed_by_user_id' => $by->id, 'appointed_at' => now()])->save();

            return $follower->load(['employee', 'department']);
        });
    }
}
