<?php

declare(strict_types=1);

namespace Modules\Workflow\Services;

use Modules\Identity\Models\User;
use Modules\Workflow\Enums\ActingAs;
use Modules\Workflow\Models\ApprovalInstanceStep;
use Modules\Workflow\Models\Delegation;

/**
 * Who may decide a step (independent of its status):
 * - a manager step: the assigned manager, or their active delegate today (on behalf of the manager);
 * - a role step: any active user with the assigned role.
 * Never the requester (D3) and never someone who approved an earlier step of the same request (E1), unless
 * the step went to them as a last resort (no other approver, owner decision).
 * HR cannot decide manager steps (they move only through escalation, R17), and an assigned
 * manager who no longer manages the requester can't either (the step is re-routed).
 */
final readonly class StepAuthority
{
    public function __construct(private ApproverResolver $resolver) {}

    /** @param  StepFacts|null  $facts  prefetched for a page of steps (the inbox); null = query live */
    public function actingAs(User $user, ApprovalInstanceStep $step, ?StepFacts $facts = null): ?ActingAs
    {
        $instance = $step->instance;

        if (! $user->is_active || $user->employee_id === $instance->requester_employee_id) {
            return null;
        }

        if ($this->resolver->exclusionsForStep($step, $facts)->excludesUser($user->id, $user->employee_id)) {
            return null;
        }

        if ($step->assigned_employee_id !== null) {
            // An assignee who no longer manages the requester (replaced, moved) can't decide, nor can their delegate.
            $assignee = $step->assignedEmployee;

            // L-V29d: an assignee who now holds the CEO / Deputy seat can't decide (nor can their delegate).
            $manages = $assignee !== null && ($facts !== null ? $facts->manages($assignee, $instance->requester) : $assignee->isManagerOf($instance->requester));

            if ($assignee === null || ! $manages || ApproverResolver::isExecutive($assignee)) {
                return null;
            }

            if ($user->employee_id === $step->assigned_employee_id) {
                return ActingAs::Assignee;
            }

            $isDelegate = $user->employee_id !== null && ($facts !== null
                ? in_array($step->assigned_employee_id, $facts->delegators, true)
                : Delegation::query()
                    ->activeOn(now())
                    ->where('delegator_employee_id', $step->assigned_employee_id)
                    ->where('delegate_employee_id', $user->employee_id)
                    ->exists());

            // V29: the CEO and the Deputy CEO never decide these steps, also not as delegates (existing ones ignored).
            return $isDelegate && ($user->employee === null || ! ApproverResolver::isExecutive($user->employee)) ? ActingAs::Delegate : null;
        }

        if ($step->assigned_role !== null && $user->hasRole($step->assigned_role)) {
            return ActingAs::Role;
        }

        return null;
    }
}
