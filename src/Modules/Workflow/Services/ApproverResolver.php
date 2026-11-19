<?php

declare(strict_types=1);

namespace Modules\Workflow\Services;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;
use Modules\Workflow\Contracts\AbsenceChecker;
use Modules\Workflow\Enums\ApprovalEventType;
use Modules\Workflow\Enums\StepStatus;
use Modules\Workflow\Models\ApprovalEvent;
use Modules\Workflow\Models\ApprovalInstance;
use Modules\Workflow\Models\ApprovalInstanceStep;
use Modules\Workflow\Models\Delegation;

/**
 * Finds who should handle a step (R15, R19, D3, E1, E2, E9).
 *
 * Department-manager step: start at a department and go UP while the manager is missing, unusable (not an
 * active employee with an active account), the requester, excluded, or absent today without a usable
 * delegate. Above the top: the 'administration' role (then 'ceo').
 *
 * Role step: active users with the role, except the requester and the excluded people; none left →
 * 'administration' → 'ceo' (same exclusions) → null.
 */
final readonly class ApproverResolver
{
    public function __construct(private AbsenceChecker $absence) {}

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

        return $this->role(Role::Administration->value, $requester, $exclusions);
    }

    public function role(string $role, Employee $requester, Exclusions $exclusions): ?Assignment
    {
        foreach (array_unique([$role, Role::Administration->value, Role::Ceo->value]) as $candidateRole) {
            if ($this->roleHasCandidates($candidateRole, $requester, $exclusions)) {
                return Assignment::role($candidateRole, $candidateRole === $role ? null : 'no_eligible_approver');
            }
        }

        return null;
    }

    /**
     * Last resort when role() finds nobody (owner decision): Administration, then the CEO, excluding ONLY the
     * requester, so the same person may approve two steps (E1 relaxed) rather than leave the step stranded.
     */
    public function lastResortRole(Employee $requester): ?Assignment
    {
        foreach ([Role::Administration->value, Role::Ceo->value] as $role) {
            if ($this->roleHasCandidates($role, $requester, new Exclusions)) {
                return Assignment::role($role, 'no_other_approver');
            }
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
     * unusable (inactive / no active account), no longer the manager of the department the step was assigned
     * in, or absent today without a usable delegate (R19).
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

        return $this->isAbsentWithoutDelegate($assignee, $today, $requester) ? 'absent' : null;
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

    public function isAbsentWithoutDelegate(Employee $manager, CarbonInterface $today, Employee $requester): bool
    {
        return $this->absence->isAbsentOn($manager, $today) && $this->delegateFor($manager, $today, $requester) === null;
    }

    /**
     * The people excluded from deciding $step: none for a step that went to the last resort (E1 relaxed, only
     * the requester stays excluded), otherwise exclusionsFor().
     */
    public function exclusionsForStep(ApprovalInstanceStep $step): Exclusions
    {
        return $this->isLastResort($step) ? new Exclusions : $this->exclusionsFor($step->instance, $step->position);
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
    public function exclusionsFor(ApprovalInstance $instance, int $position): Exclusions
    {
        $exclusions = new Exclusions;

        foreach ($instance->steps()->where('position', '<', $position)->get() as $step) {
            if ($step->status === StepStatus::Approved) {
                $exclusions = $exclusions->with($step->decided_by_user_id, $step->on_behalf_of_employee_id);

                $decider = $step->decided_by_user_id === null ? null : User::query()->find($step->decided_by_user_id);
                $exclusions = $exclusions->with(null, $decider?->employee_id);
            }

            if ($step->status === StepStatus::Skipped && $step->skip_reason === 'submitted_on_behalf' && $instance->submitted_by_user_id !== null) {
                $submitter = User::query()->find($instance->submitted_by_user_id);
                $exclusions = $exclusions->with($instance->submitted_by_user_id, $submitter?->employee_id);
            }
        }

        return $exclusions;
    }

    private function canTakeManagerStep(Employee $manager, Employee $requester, Exclusions $exclusions, CarbonInterface $today): bool
    {
        return $manager->id !== $requester->id
            && $this->isUsable($manager)
            && ! $exclusions->excludesEmployee($manager)
            && ! $this->isAbsentWithoutDelegate($manager, $today, $requester);
    }
}
