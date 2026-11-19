<?php

declare(strict_types=1);

namespace Modules\Organization\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Employees\Models\Employee;
use Modules\Organization\Models\Department;

/**
 * Business rules shared by creating and updating departments.
 */
final class DepartmentRules
{
    /**
     * The parent must be active, and (for an existing department) must not be the department
     * itself or one of its descendants (no cycles). For a move, call lockTree() first.
     */
    public function assertValidParent(?string $parentId, ?Department $department = null): void
    {
        if ($parentId === null) {
            return;
        }

        if ($department !== null && in_array($parentId, $department->subtreeIds(), true)) {
            throw ValidationException::withMessages(['parent_id' => __('organization.parent_cycle')]);
        }

        $parent = Department::query()->find($parentId);

        if ($parent === null || ! $parent->is_active) {
            throw ValidationException::withMessages(['parent_id' => __('organization.parent_inactive')]);
        }
    }

    /**
     * Transaction-scoped lock for changes to the department tree (parent changes, activation). Call inside
     * a transaction; it is released on commit / rollback.
     */
    public function lockTree(): void
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['departments.tree']);
    }

    /**
     * The manager must be an active employee. Call inside a transaction: the employee's row is locked, so a
     * concurrent termination (which locks the same row and checks managed departments, P4) is serialized.
     */
    public function assertValidManager(?string $employeeId): void
    {
        if ($employeeId === null) {
            return;
        }

        $employee = Employee::query()->whereKey($employeeId)->lockForUpdate()->first();

        if ($employee === null || ! $employee->isActive()) {
            throw ValidationException::withMessages(['manager_employee_id' => __('organization.manager_inactive')]);
        }
    }
}
