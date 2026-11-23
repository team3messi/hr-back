<?php

declare(strict_types=1);

namespace Modules\Workflow\Services;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;
use Modules\Workflow\Enums\ApprovalEventType;
use Modules\Workflow\Enums\StepStatus;
use Modules\Workflow\Models\ApprovalEvent;
use Modules\Workflow\Models\ApprovalInstance;
use Modules\Workflow\Models\ApprovalInstanceStep;
use Modules\Workflow\Models\Delegation;

/**
 * Finds who should handle a step (R15, D3, E1, E2, E9; V12).
 *
 * Department-manager step: start at a department and go UP while the manager is missing, unusable (not an
 * active employee with an active account), the requester or excluded. A manager on leave KEEPS the step (V12,
 * reverses R19): they decide from anywhere, or their delegate does. Above the top: the 'hr' role (then 'ceo').
 *
 * Role step: active users with the role, except the requester and the excluded people; none left →
 * 'hr' → 'ceo' (same exclusions) → null.
 */
final readonly class ApproverResolver
{
    public function manager(Employee $requester, ?Department $start, Exclusions $exclusions, CarbonInterface $today): ?Assignment
    {
        $department = $start;
        $visited = [];

        while ($department !== null && ! isset($visited[$department->id])) {
            $visited[$department->id] = true;
            $manager = $department->manager;

            if ($manager !== null && $this->canTakeManagerStep($manager, $requester, $exclusions, $today)) {
                return Assignment::manager($manager, $department->id);
            }

            $department = $department->parent;
        }

        return $this->role(Role::Hr->value, $requester, $exclusions);
    }

    public function role(string $role, Employee $requester, Exclusions $exclusions): ?Assignment
    {
        foreach (array_unique([$role, Role::Hr->value, Role::Ceo->value]) as $candidateRole) {
            if ($this->roleHasCandidates($candidateRole, $requester, $exclusions)) {
                return Assignment::role($candidateRole, $candidateRole === $role ? null : 'no_eligible_approver');
            }
        }

        return null;
    }

    /**
     * Last resort when role() finds nobody (owner decision): HR, then the CEO, excluding ONLY the
     * requester, so the same person may approve two steps (E1 relaxed) rather than leave the step stranded.
     */
    public function lastResortRole(Employee $requester, ?Exclusions $exclusions = null): ?Assignment
    {
        // The submitter stays excluded even here (G-26 / P-B14): only earlier approvers are relaxed (E1).
        $exclusions ??= new Exclusions;

        foreach ([Role::Hr->value, Role::Ceo->value] as $role) {
            if ($this->roleHasCandidates($role, $requester, $exclusions)) {
                return Assignment::role($role, 'no_other_approver');
            }
        }

        // G-26 edge (owner): ONLY when excluding the submitter is what left HR / the CEO empty, the Deputy CEO decides
        // (never back to the submitter). Otherwise the general last resort stays HR → CEO (nobody → no approver).
        $submitterWasTheOnlyOne = $this->roleHasCandidates(Role::Hr->value, $requester, new Exclusions)
            || $this->roleHasCandidates(Role::Ceo->value, $requester, new Exclusions);

        if ($submitterWasTheOnlyOne && $this->roleHasCandidates(Role::DeputyCeo->value, $requester, $exclusions)) {
            return Assignment::role(Role::DeputyCeo->value, 'no_other_approver');
        }

        return null;
    }

    /** Active users holding $role who may decide for this requester. */
    public function roleHasCandidates(string $role, Employee $requester, Exclusions $exclusions): bool
    {
        return $this->roleCandidates($role, $requester, $exclusions)->exists();
    }

    /** @return Builder<User> Active users holding $role, except the requester and the excluded people. */
    public function roleCandidates(string $role, Employee $requester, Exclusions $exclusions): Builder
    {
        return User::query()
            ->where('is_active', true)
            ->whereHas('roles', fn (Builder $query) => $query->where('name', $role))
            ->whereNotIn('id', $exclusions->userIds)
            ->where(fn (Builder $query) => $query->whereNull('employee_id')
                ->orWhereNotIn('employee_id', [$requester->id, ...$exclusions->employeeIds]));
    }

    /**
     * Why the employee assigned to a manager step can no longer handle it, or null when they still can:
     * unusable (inactive / no active account) or no longer the manager of the department the step was assigned
     * in. Being on leave is NOT a reason (V12).
     */
    public function ineligibility(Employee $assignee, ?string $assignedDepartmentId, Employee $requester, CarbonInterface $today): ?string
    {
        if (! $this->isUsable($assignee)) {
            return 'assignee_unusable';
        }

        $department = $assignedDepartmentId === null ? null : Department::query()->find($assignedDepartmentId);

        if ($department === null || $department->manager_employee_id !== $assignee->id || ! $assignee->isManagerOf($requester)) {
            return 'no_longer_manager';
        }

        return null;
    }

    /** An active employee with an active login account. */
    public function isUsable(Employee $employee): bool
    {
        return $employee->isActive() && $employee->user !== null && $employee->user->is_active;
    }

    /** The manager's usable delegate today (never the requester), if any. */
    public function delegateFor(Employee $manager, CarbonInterface $today, ?Employee $requester = null): ?Employee
    {
        $delegations = Delegation::query()
            ->activeOn($today)
            ->where('delegator_employee_id', $manager->id)
            ->with('delegate.user')
            ->get();

        foreach ($delegations as $delegation) {
            $delegate = $delegation->delegate;

            if ($this->isUsable($delegate) && $delegate->id !== $requester?->id) {
                return $delegate;
            }
        }

        return null;
    }

    /**
     * The people excluded from deciding $step: none for a step that went to the last resort (E1 relaxed, only
     * the requester stays excluded), otherwise exclusionsFor().
     */
    public function exclusionsForStep(ApprovalInstanceStep $step): Exclusions
    {
        return $this->isLastResort($step) ? $this->submitterExclusions($step->instance) : $this->exclusionsFor($step->instance, $step->position);
    }

    /** Whether the step was assigned as a last resort (meta reason no_other_approver). */
    public function isLastResort(ApprovalInstanceStep $step): bool
    {
        return ApprovalEvent::query()
            ->where('approval_instance_step_id', $step->id)
            ->where('type', ApprovalEventType::Assigned)
            ->where('meta->reason', 'no_other_approver')
            ->exists();
    }

    /**
     * Earlier approvers of the instance (steps before $position), and the manager whose step was skipped
     * because they submitted on behalf of the requester (E1, D4).
     */
    /** The person who submitted the request (on someone's behalf or not): never decides any of its steps. */
    public function submitterExclusions(ApprovalInstance $instance): Exclusions
    {
        if ($instance->submitted_by_user_id === null) {
            return new Exclusions;
        }

        $submitter = User::query()->find($instance->submitted_by_user_id);

        return (new Exclusions)->with($instance->submitted_by_user_id, $submitter?->employee_id);
    }

    public function exclusionsFor(ApprovalInstance $instance, int $position): Exclusions
    {
        // P-B14 (docs/security/audit-2026-11.md §6.1): the submitter is ALWAYS excluded from the steps, not only when their own manager
        // step was skipped.
        $exclusions = $this->submitterExclusions($instance);

        foreach ($instance->steps()->where('position', '<', $position)->get() as $step) {
            if ($step->status === StepStatus::Approved) {
                $exclusions = $exclusions->with($step->decided_by_user_id, $step->on_behalf_of_employee_id);

                $decider = $step->decided_by_user_id === null ? null : User::query()->find($step->decided_by_user_id);
                $exclusions = $exclusions->with(null, $decider?->employee_id);
            }

        }

        return $exclusions;
    }

    private function canTakeManagerStep(Employee $manager, Employee $requester, Exclusions $exclusions, CarbonInterface $today): bool
    {
        return $manager->id !== $requester->id
            && $this->isUsable($manager)
            && ! $exclusions->excludesEmployee($manager);
    }
}
