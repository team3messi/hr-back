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
 * Finds who should handle a step (D3, E1, E2, E9; V12; V29).
 *
 * V29: HR owns every approval; the CEO is never an approver here, the Deputy CEO only as the documented fallback.
 * - Department-manager step: the manager of the requester's OWN department only (no climbing the tree). None, not
 *   usable, the requester themself (a manager's own request) or excluded → no manager: the engine skips the step
 *   (`no_department_manager`) and the HR step decides. A manager on leave KEEPS the step (V12).
 * - Role step: active users with the role, except the requester and the excluded people; none left → HR (hrOrDeputy).
 * - HR: an HR member's OWN request goes to another active HR member who is not on approved leave today; only when
 *   none is available, the Deputy CEO. Anyone else's request stays with HR even if every HR member is on leave
 *   (V12 style); only with NO active HR user left, the Deputy CEO.
 */
final readonly class ApproverResolver
{
    public function __construct(private AbsenceChecker $absence) {}

    /** V29: the manager of the requester's own department, or null (no manager step: straight to HR). */
    public function manager(Employee $requester, Exclusions $exclusions): ?Assignment
    {
        $department = $requester->department;
        $manager = $department->manager;

        if ($manager === null || ! $this->canTakeManagerStep($manager, $requester, $exclusions)) {
            return null;
        }

        return Assignment::manager($manager, $department->id);
    }

    /**
     * V29 / P6: the chain editor accepts only the hr role (SyncApprovalChainStepsRequest::STEP_ROLES), so every role
     * step, also a ceo / deputy_ceo or legacy role saved before V29, is an HR step: an executive role is never assigned
     * directly (the Deputy only through the HR fallback).
     */
    public function role(string $role, Employee $requester, Exclusions $exclusions, CarbonInterface $today): ?Assignment
    {
        return $this->hrOrDeputy($requester, $exclusions, $today);
    }

    /**
     * V29: HR, or the Deputy CEO when no HR member may decide (see the class rules); never the CEO. Null when not
     * even the Deputy is there.
     */
    public function hrOrDeputy(Employee $requester, Exclusions $exclusions, CarbonInterface $today): ?Assignment
    {
        $hr = $this->roleCandidates(Role::Hr->value, $requester, $exclusions);

        $available = $this->isHrMember($requester)
            ? $hr->with('employee')->get()->contains(fn (User $u): bool => $u->employee === null || ! $this->absence->isAbsentOn($u->employee, $today))
            : $hr->exists();

        if ($available) {
            return Assignment::role(Role::Hr->value);
        }

        if ($this->roleHasCandidates(Role::DeputyCeo->value, $requester, $exclusions)) {
            return Assignment::role(Role::DeputyCeo->value, 'no_hr_available');
        }

        return null;
    }

    /**
     * Last resort when nobody is eligible with the E1 exclusions (owner decision): HR or, per V29, the Deputy CEO,
     * excluding ONLY the submitter, so the same person may approve two steps (E1 relaxed) rather than leave the step
     * stranded. Never the CEO (V29).
     */
    public function lastResortRole(Employee $requester, ?Exclusions $exclusions = null, ?CarbonInterface $today = null): ?Assignment
    {
        // The submitter stays excluded even here (G-26 / P-B14): only earlier approvers are relaxed (E1).
        $assignment = $this->hrOrDeputy($requester, $exclusions ?? new Exclusions, $today ?? now());

        return $assignment === null ? null : Assignment::role($assignment->role ?? Role::Hr->value, 'no_other_approver');
    }

    /** An HR member (V29): their own request needs ANOTHER available HR member. */
    public function isHrMember(Employee $employee): bool
    {
        return $employee->user !== null && $employee->user->hasRole(Role::Hr->value);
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

        // L-V29d: a manager who now holds the CEO / Deputy CEO seat never decides a manager step (it moves to HR).
        if (self::isExecutive($assignee)) {
            return 'assignee_executive';
        }

        $department = $assignedDepartmentId === null ? null : Department::query()->find($assignedDepartmentId);

        // V29: only the manager of the requester's OWN department keeps a manager step.
        if ($department === null || $department->id !== $requester->department_id || $department->manager_employee_id !== $assignee->id) {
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

            if ($this->isUsable($delegate) && $delegate->id !== $requester?->id && ! self::isExecutive($delegate)) {
                return $delegate;
            }
        }

        return null;
    }

    /**
     * The people excluded from deciding $step: none for a step that went to the last resort (E1 relaxed, only
     * the requester stays excluded), otherwise exclusionsFor().
     */
    /** @param  StepFacts|null  $facts  prefetched for a page of steps (the inbox, read-only); null = query live */
    public function exclusionsForStep(ApprovalInstanceStep $step, ?StepFacts $facts = null): Exclusions
    {
        if ($facts === null) {
            return $this->isLastResort($step) ? $this->submitterExclusions($step->instance) : $this->exclusionsFor($step->instance, $step->position);
        }

        // The same rule as below, from the prefetched facts and the loaded `instance.steps`.
        $instance = $step->instance;
        $exclusions = $instance->submitted_by_user_id === null
            ? new Exclusions
            : (new Exclusions)->with($instance->submitted_by_user_id, $facts->employeeOfUser($instance->submitted_by_user_id));

        if ($facts->isLastResort($step)) {
            return $exclusions;
        }

        foreach ($instance->steps->where('position', '<', $step->position) as $earlier) {
            if ($earlier->status === StepStatus::Approved) {
                $exclusions = $exclusions->with($earlier->decided_by_user_id, $earlier->on_behalf_of_employee_id)
                    ->with(null, $facts->employeeOfUser($earlier->decided_by_user_id));
            }
        }

        return $exclusions;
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
        // P-B14 (docs/SECURITY.md): the submitter is ALWAYS excluded from the steps, not only when their own manager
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

    /** V29: the CEO and the Deputy CEO never take a step as a delegate (existing such delegations are ignored). */
    public static function isExecutive(Employee $employee): bool
    {
        return $employee->user !== null && $employee->user->hasRole([Role::Ceo->value, Role::DeputyCeo->value]);
    }

    private function canTakeManagerStep(Employee $manager, Employee $requester, Exclusions $exclusions): bool
    {
        // V29: a CEO / Deputy CEO heading the department counts as no manager (skipped, HR decides).
        return $manager->id !== $requester->id
            && ! self::isExecutive($manager)
            && $this->isUsable($manager)
            && ! $exclusions->excludesEmployee($manager);
    }
}
