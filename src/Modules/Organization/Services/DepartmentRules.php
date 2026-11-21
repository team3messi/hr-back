<?php

declare(strict_types=1);

namespace Modules\Organization\Services;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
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

    /**
     * Nobody appoints themselves a department manager (H-03, G-07): a manager gets subtree profiles, first-stage
     * approvals, evaluations and complaint routing. Another holder of `organization.manage` must do it.
     *
     * @throws AuthorizationException
     */
    public function assertNotSelfAppointed(User $actor, ?string $managerEmployeeId): void
    {
        if ($managerEmployeeId !== null && $actor->employee_id !== null && self::sameId($actor->employee_id, $managerEmployeeId)) {
            throw new AuthorizationException(__('organization.self_manager'));
        }
    }

    /**
     * Nor do they gain manager reach by moving a department under one they manage (directly or as an ancestor's
     * manager). A move inside a subtree they already manage gains nothing and stays allowed. Call after lockTree().
     *
     * @throws AuthorizationException
     */
    public function assertNoSelfReach(User $actor, ?string $parentId, Department $department): void
    {
        if ($parentId === null || $actor->employee_id === null) {
            return;
        }

        $reach = $this->reachOf($actor);

        if (in_array(Str::lower($parentId), $reach, true) && ! in_array(Str::lower($department->id), $reach, true)) {
            throw new AuthorizationException(__('organization.self_manager'));
        }
    }

    /**
     * H-26: nor by moving an EMPLOYEE into a department they head (directly or as an ancestor's manager): another
     * HR member must do it. A move between departments already in their reach gains nothing and stays allowed.
     *
     * @throws AuthorizationException
     */
    public function assertNoSelfReachOverEmployee(User $actor, string $newDepartmentId, ?string $currentDepartmentId): void
    {
        $reach = $this->reachOf($actor);

        if (in_array(Str::lower($newDepartmentId), $reach, true)
            && ($currentDepartmentId === null || ! in_array(Str::lower($currentDepartmentId), $reach, true))) {
            throw new AuthorizationException(__('organization.self_manager_employee'));
        }
    }

    /**
     * Lower-case ids of the departments the actor heads and all their sub-departments.
     *
     * @return list<string>
     */
    private function reachOf(User $actor): array
    {
        if ($actor->employee_id === null) {
            return [];
        }

        $managed = Department::query()->where('manager_employee_id', $actor->employee_id)->pluck('id')->all();

        return array_map(Str::lower(...), Department::subtreeIdsOf(array_values(array_filter($managed, is_string(...)))));
    }

    /**
     * Compares two uuids as Postgres does (case-insensitively): validation accepts an upper-case uuid, so a plain ===
     * on the request string would let `strtoupper(own id)` skip the self checks (G-07 re-verification).
     */
    private static function sameId(string $a, string $b): bool
    {
        return Str::lower($a) === Str::lower($b);
    }
}
