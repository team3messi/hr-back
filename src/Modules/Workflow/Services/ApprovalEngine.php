<?php

declare(strict_types=1);

namespace Modules\Workflow\Services;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use Modules\Calendar\Exceptions\NoWorkingDayFound;
use Modules\Calendar\Services\WorkCalendar;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;
use Modules\Workflow\Contracts\Approvable;
use Modules\Workflow\Enums\ActingAs;
use Modules\Workflow\Enums\ApprovalEventType;
use Modules\Workflow\Enums\ApproverKind;
use Modules\Workflow\Enums\InstanceStatus;
use Modules\Workflow\Enums\StepStatus;
use Modules\Workflow\Events\InstanceApproved;
use Modules\Workflow\Events\InstanceCancelled;
use Modules\Workflow\Events\InstanceRejected;
use Modules\Workflow\Events\StepActivated;
use Modules\Workflow\Events\StepDecided;
use Modules\Workflow\Events\StepEscalated;
use Modules\Workflow\Events\StepReminded;
use Modules\Workflow\Models\ApprovalChain;
use Modules\Workflow\Models\ApprovalChainStep;
use Modules\Workflow\Models\ApprovalEvent;
use Modules\Workflow\Models\ApprovalInstance;
use Modules\Workflow\Models\ApprovalInstanceStep;

/**
 * The approval engine. Request modules call submit() and cancel(); approvers decide through approve() and
 * reject(); the scheduler calls remind(), escalate() and rerouteIfIneligible().
 *
 * Every operation runs in a transaction that locks the instance row, calls the subject's Approvable hooks
 * inside it, writes the timeline (approval_events) and dispatches the Workflow events AFTER COMMIT.
 */
final readonly class ApprovalEngine
{
    /** Timeline events that request modules may record through recordEvent(). */
    public const array EXTERNAL_EVENT_TYPES = [ApprovalEventType::Shortened, ApprovalEventType::Refunded];

    public function __construct(
        private ApproverResolver $resolver,
        private StepAuthority $authority,
        private WorkCalendar $calendar,
        private AuditLogger $audit,
    ) {}

    /**
     * Starts the approval of $subject with a snapshot of the active chain for its request type (D1).
     * When the submitter has manager rights over the requester, department-manager steps are skipped (D4, E9).
     * V44: the request of an active HR member is approved at once (earlier steps skipped, the last approved by the
     * HR member themself; reason hr_auto_approved).
     *
     * @throws ValidationException 422: inactive (terminated) requester, no active chain, already submitted, or nobody can approve a step (E2)
     */
    public function submit(Approvable&Model $subject, User $submitter): ApprovalInstance
    {
        return DB::transaction(function () use ($subject, $submitter): ApprovalInstance {
            $requester = $subject->requesterEmployee();
            $requestType = $subject->requestType();

            if (! $requester->isActive()) {
                throw ValidationException::withMessages(['request' => __('workflow.requester_inactive')]);
            }

            $chain = ApprovalChain::query()->where('request_type', $requestType->value)->where('is_active', true)->with('steps')->first();

            if ($chain === null || $chain->steps->isEmpty()) {
                throw ValidationException::withMessages(['request' => __('workflow.no_active_chain')]);
            }

            $alreadySubmitted = ApprovalInstance::query()
                ->where('subject_type', $subject->getMorphClass())
                ->where('subject_id', $subject->getKey())
                ->exists();

            if ($alreadySubmitted) {
                throw ValidationException::withMessages(['request' => __('workflow.already_submitted')]);
            }

            $submitterEmployee = $submitter->employee;
            $onBehalf = $submitter->employee_id !== $requester->id;
            $skipManagerSteps = $onBehalf && $submitterEmployee !== null && $submitterEmployee->isManagerOf($requester);

            // V44 (client decision, supersedes V29 (4)): an active HR member's own request is approved at once.
            $autoApprove = User::query()->where('employee_id', $requester->id)->where('is_active', true)
                ->role(Role::Hr->value)->exists();

            if (! $autoApprove) {
                $this->ensureEveryStepHasAnApprover($chain, $requester, $skipManagerSteps ? $submitter : null);
            }

            $instance = ApprovalInstance::query()->create([
                'subject_type' => $subject->getMorphClass(),
                'subject_id' => $subject->getKey(),
                'request_type' => $requestType,
                'approval_chain_id' => $chain->id,
                'requester_employee_id' => $requester->id,
                'submitted_by_user_id' => $submitter->id,
                'status' => InstanceStatus::Pending,
                'submitted_at' => now(),
            ]);

            foreach ($chain->steps as $chainStep) {
                $instance->steps()->create([
                    'position' => $chainStep->position,
                    'approver_kind' => $chainStep->approver_kind,
                    'approver_role' => $chainStep->approver_role,
                    'label_ar' => $chainStep->label_ar,
                    'label_en' => $chainStep->label_en,
                    'reminder_after_working_days' => $chainStep->reminder_after_working_days,
                    'escalate_after_working_days' => $chainStep->escalate_after_working_days,
                    'status' => StepStatus::Waiting,
                ]);
            }

            $this->event($instance, null, $onBehalf ? ApprovalEventType::SubmittedOnBehalf : ApprovalEventType::Submitted, $submitter->id, meta: $onBehalf ? [
                'submitted_by_employee_id' => $submitter->employee_id,
                'manager_rights' => $skipManagerSteps,
            ] : null);

            if ($autoApprove) {
                // V44: the earlier steps are skipped and the last one is approved by the HR member themself (request
                // modules read the final approver, e.g. memos, fingerprint corrections); advance() then approves
                // through the same final path.
                $requesterUser = User::query()->where('employee_id', $requester->id)->where('is_active', true)
                    ->role(Role::Hr->value)->firstOrFail();
                $steps = $instance->steps()->get();
                $last = $steps->last();

                foreach ($steps as $step) {
                    if ($step->is($last)) {
                        $step->forceFill([
                            'status' => StepStatus::Approved,
                            'decided_by_user_id' => $requesterUser->id,
                            'decided_at' => now(),
                        ])->save();
                        $this->event($instance, $step, ApprovalEventType::Approved, $requesterUser->id, meta: ['reason' => 'hr_auto_approved']);

                        continue;
                    }

                    $step->forceFill(['status' => StepStatus::Skipped, 'skip_reason' => 'hr_auto_approved'])->save();
                    $this->event($instance, $step, ApprovalEventType::Skipped, null, meta: ['reason' => 'hr_auto_approved']);
                }

                $this->audit->record(AuditAction::ApprovalDecided, $instance, meta: [
                    'decision' => 'auto_approved',
                    'reason' => 'hr_auto_approved',
                    'request_type' => $instance->request_type->value,
                ], actorUserId: $submitter->id);
            }

            $this->advance($instance, $requester, $skipManagerSteps);

            return $instance->refresh()->load('steps');
        });
    }

    /**
     * Approves a pending step; the next step is activated, or the request is approved after the last one
     * ($subject->onFinalApproval()).
     *
     * @throws ValidationException 422 when the step is no longer pending (e.g. a concurrent decision)
     * @throws AuthorizationException 403 when $user may not decide this step
     */
    public function approve(ApprovalInstanceStep $step, User $user, ?string $note = null): ApprovalInstance
    {
        return $this->decide($step, $user, StepStatus::Approved, $note);
    }

    /**
     * Rejects a pending step with a required reason (D2); the request ends ($subject->onRejected()).
     *
     * @throws ValidationException 422 when the reason is empty or the step is no longer pending
     * @throws AuthorizationException 403 when $user may not decide this step
     */
    public function reject(ApprovalInstanceStep $step, User $user, string $reason): ApprovalInstance
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => __('workflow.reason_required')]);
        }

        return $this->decide($step, $user, StepStatus::Rejected, $reason);
    }

    /**
     * Cancels a pending or approved request ($subject->onCancelled()), e.g. approved leave cancelled before it
     * starts (R16) or requests cancelled at termination (E6). Who may cancel is decided by the subject's module;
     * the engine does not authorize it.
     *
     * @throws ValidationException 422 when the request is rejected, cancelled or completed
     */
    public function cancel(ApprovalInstance $instance, ?User $user, ?string $reason = null): ApprovalInstance
    {
        return $this->end($instance, $user, $reason, [InstanceStatus::Pending, InstanceStatus::Approved], 'workflow.not_cancellable', 'cancelled');
    }

    /**
     * Withdraws a request that is still PENDING (checked under the instance lock, so a decision made at the same
     * moment wins): same effects as cancel() ($subject->onCancelled(), status cancelled, InstanceCancelled).
     * Who may withdraw is decided by the subject's module.
     *
     * @throws ValidationException 422 when the request is no longer pending (e.g. approved meanwhile)
     */
    public function withdraw(ApprovalInstance $instance, ?User $user, ?string $reason = null): ApprovalInstance
    {
        return $this->end($instance, $user, $reason, [InstanceStatus::Pending], 'workflow.not_withdrawable', 'withdrawn');
    }

    /**
     * Marks an approved request as completed (D11, e.g. leave after its last day) with a 'completed' timeline
     * event, under the instance lock. A no-op when it is already completed.
     *
     * @throws ValidationException 422 when the request is not approved
     */
    public function complete(ApprovalInstance $instance): void
    {
        DB::transaction(function () use ($instance): void {
            $instance = $this->lockInstance($instance->id);

            if ($instance->status === InstanceStatus::Completed) {
                return;
            }

            if ($instance->status !== InstanceStatus::Approved) {
                throw ValidationException::withMessages(['request' => __('workflow.not_completable')]);
            }

            $instance->forceFill(['status' => InstanceStatus::Completed])->save();
            $this->event($instance, null, ApprovalEventType::Completed, null);
        });
    }

    /**
     * Appends a timeline event recorded by the request's module, under the instance lock, without changing any
     * status. Only the types the engine does not produce itself are accepted: shortened (HR shortened approved
     * leave, E11) and refunded (E4: days given back after a holiday / weekend change; meta {dates, amount}).
     *
     * @param  array<string, mixed>|null  $meta
     *
     * @throws LogicException for any other event type
     */
    public function recordEvent(ApprovalInstance $instance, ApprovalEventType $type, ?User $actor, ?string $note = null, ?array $meta = null): void
    {
        if (! in_array($type, self::EXTERNAL_EVENT_TYPES, true)) {
            throw new LogicException("Approval event '{$type->value}' is recorded by the engine itself.");
        }

        DB::transaction(function () use ($instance, $type, $actor, $note, $meta): void {
            $instance = $this->lockInstance($instance->id);
            $this->event($instance, null, $type, $actor?->id, note: $note, meta: $meta);
        });
    }

    /** Sends the reminder of a pending step once (R17, D11). Returns false when it was not due any more. */
    public function remind(string $stepId): bool
    {
        return DB::transaction(function () use ($stepId): bool {
            $step = $this->lockStepOfPendingInstance($stepId);

            if ($step === null || $step->reminded_at !== null || $step->remind_at === null || $step->remind_at->isFuture()) {
                return false;
            }

            $step->forceFill(['reminded_at' => now()])->save();
            $this->event($step->instance, $step, ApprovalEventType::Reminded, null, to: $step->assigned_employee_id);
            $this->dispatchAfterCommit([new StepReminded($step->id)]);

            return true;
        });
    }

    /**
     * Escalates an overdue department-manager step to HR (E9, V29: never the next manager up); the clock
     * restarts. Returns false when it was not due any more or the request is being changed by someone else.
     */
    public function escalate(string $stepId): bool
    {
        return DB::transaction(function () use ($stepId): bool {
            $step = $this->lockedManagerStep($stepId);

            if ($step === null || $step->assigned_employee_id === null || $step->escalate_at === null || $step->escalate_at->isFuture()) {
                return false;
            }

            // V29: an overdue manager step goes to HR (never a parent manager, the CEO or, outside the HR fallback, the Deputy).
            $exclusions = $this->resolver->exclusionsFor($step->instance, $step->position)->with(null, $step->assigned_employee_id);
            $requester = $step->instance->requester;
            $assignment = $this->resolver->role(Role::Hr->value, $requester, $exclusions, now())
                ?? $this->lastResort($step->instance, $step, $requester);

            $this->moveStep($step, ApprovalEventType::Escalated, $assignment, $step->escalation_level + 1, []);

            return true;
        });
    }

    /**
     * Re-resolves a pending department-manager step whose assignee can no longer handle it: unusable (inactive /
     * no active account) or no longer the manager of the department it was assigned in (or of the requester); a
     * manager on leave keeps the step (V12). V29: only the manager of the REQUESTER's own department may take it
     * (E1 exclusions, skipping the managers the step was already escalated away from); none → the step is skipped. Run right after a manager change
     * or a termination. Returns false when the
     * assignee is still eligible (or the request is being changed by someone else at this moment).
     */
    public function rerouteIfIneligible(string $stepId): bool
    {
        return DB::transaction(function () use ($stepId): bool {
            $step = $this->lockedManagerStep($stepId);
            $assignee = $step?->assignedEmployee;

            if ($step === null || $assignee === null) {
                return false;
            }

            $requester = $step->instance->requester;
            $reason = $this->resolver->ineligibility($assignee, $step->assigned_department_id, $requester, now());

            if ($reason === null) {
                return false;
            }

            $exclusions = $this->resolver->exclusionsFor($step->instance, $step->position);

            foreach ($this->escalatedAwayFrom($step) as $employeeId) {
                $exclusions = $exclusions->with(null, $employeeId);
            }

            $assignment = $this->resolver->manager($requester, $exclusions);

            if ($assignment === null) {
                // V29: no usable manager of the requester's own department any more → the step is skipped, HR decides.
                $step->forceFill(['status' => StepStatus::Skipped, 'skip_reason' => 'no_department_manager', 'remind_at' => null, 'escalate_at' => null])->save();
                $this->event($step->instance, $step, ApprovalEventType::Skipped, null, from: $assignee->id, meta: ['reason' => 'no_department_manager', 'reroute_reason' => $reason]);
                $this->advance($step->instance, $requester, false);

                return true;
            }

            $this->moveStep($step, ApprovalEventType::Rerouted, $assignment, null, ['reroute_reason' => $reason]);

            return true;
        });
    }

    /**
     * V29, once for steps already in flight: an open step held by the CEO / the Deputy CEO (outside the HR-own-request
     * fallback) or by a manager who is not the manager of the requester's own department is re-routed: a manager step
     * to the own-department manager, else HR; a role step to HR (or, per V29, the Deputy). Idempotent: a step already
     * where V29 puts it is left alone (no event). Returns whether the step moved.
     */
    public function rerouteForV29(string $stepId): bool
    {
        return DB::transaction(function () use ($stepId): bool {
            $step = $this->lockStepOfPendingInstance($stepId);

            if ($step === null) {
                return false;
            }

            $instance = $step->instance;
            $requester = $instance->requester;
            $exclusions = $this->resolver->exclusionsForStep($step);
            $executive = in_array($step->assigned_role, [Role::Ceo->value, Role::DeputyCeo->value], true);

            if ($step->assigned_employee_id !== null && $step->approver_kind === ApproverKind::DepartmentManager) {
                $own = $requester->department->manager_employee_id;

                $assignee = $step->assignedEmployee;

                if ($step->assigned_department_id === $requester->department_id && $own === $step->assigned_employee_id
                    && $assignee !== null && ! ApproverResolver::isExecutive($assignee)) {
                    return false;
                }

                $assignment = $this->resolver->manager($requester, $exclusions);
            } elseif ($executive) {
                $assignment = null;
            } else {
                return false;
            }

            $assignment ??= $this->resolver->role(Role::Hr->value, $requester, $exclusions, now())
                ?? $this->lastResort($instance, $step, $requester);

            if ($assignment->employee === null && $assignment->role === $step->assigned_role) {
                return false; // e.g. the Deputy CEO legitimately holds an HR member's own request (no HR available)
            }

            $this->moveStep($step, ApprovalEventType::Rerouted, $assignment, null, ['reroute_reason' => 'v29']);

            return true;
        });
    }

    /** @param  list<InstanceStatus>  $allowed */
    private function end(ApprovalInstance $instance, ?User $user, ?string $reason, array $allowed, string $errorKey, string $mode): ApprovalInstance
    {
        $instance = DB::transaction(function () use ($instance, $user, $reason, $allowed, $errorKey, $mode): ApprovalInstance {
            $instance = $this->lockInstance($instance->id);

            if (! in_array($instance->status, $allowed, true)) {
                throw ValidationException::withMessages(['request' => __($errorKey)]);
            }

            $this->skipOpenSteps($instance, 'cancelled');

            $instance->forceFill([
                'status' => InstanceStatus::Cancelled,
                'current_position' => null,
                'finished_at' => now(),
                'cancelled_by_user_id' => $user?->id,
                'cancel_reason' => $reason,
            ])->save();

            $this->event($instance, null, ApprovalEventType::Cancelled, $user?->id, note: $reason, meta: ['mode' => $mode]);
            $this->subjectOf($instance)->onCancelled($instance);
            $this->dispatchAfterCommit([new InstanceCancelled($instance->id)]);

            return $instance;
        });

        return $instance->load('steps');
    }

    private function decide(ApprovalInstanceStep $step, User $user, StepStatus $decision, ?string $note): ApprovalInstance
    {
        $instance = DB::transaction(function () use ($step, $user, $decision, $note): ApprovalInstance {
            $instance = $this->lockInstance($step->approval_instance_id);
            $step = ApprovalInstanceStep::query()->with('instance')->findOrFail($step->id);

            if ($instance->status !== InstanceStatus::Pending || $step->status !== StepStatus::Pending) {
                throw ValidationException::withMessages(['step' => __('workflow.step_not_pending')]);
            }

            $actingAs = $this->authority->actingAs($user, $step);

            if ($actingAs === null) {
                throw new AuthorizationException(__('workflow.cannot_decide'));
            }

            $onBehalfOf = $actingAs === ActingAs::Delegate ? $step->assigned_employee_id : null;

            $step->forceFill([
                'status' => $decision,
                'decided_by_user_id' => $user->id,
                'on_behalf_of_employee_id' => $onBehalfOf,
                'note' => $note,
                'decided_at' => now(),
                'remind_at' => null,
                'escalate_at' => null,
            ])->save();

            $type = $decision === StepStatus::Approved ? ApprovalEventType::Approved : ApprovalEventType::Rejected;
            $this->event($instance, $step, $type, $user->id, onBehalfOf: $onBehalfOf, note: $note, meta: ['acting_as' => $actingAs->value]);

            $this->audit->record(AuditAction::ApprovalDecided, $instance, meta: [
                'step_id' => $step->id,
                'position' => $step->position,
                'decision' => $decision->value,
                'request_type' => $instance->request_type->value,
                'on_behalf_of_employee_id' => $onBehalfOf,
            ], actorUserId: $user->id);

            $this->dispatchAfterCommit([new StepDecided($step->id)]);

            if ($decision === StepStatus::Rejected) {
                $this->skipOpenSteps($instance, 'rejected');
                $instance->forceFill(['status' => InstanceStatus::Rejected, 'current_position' => null, 'finished_at' => now()])->save();
                $this->subjectOf($instance)->onRejected($instance);
                $this->dispatchAfterCommit([new InstanceRejected($instance->id)]);

                return $instance;
            }

            $this->advance($instance, $instance->requester, false);

            return $instance->refresh();
        });

        return $instance->load('steps');
    }

    /**
     * Activates the next waiting step (skipping manager steps for an on-behalf submission by a manager), or
     * approves the request when no step is left.
     */
    private function advance(ApprovalInstance $instance, Employee $requester, bool $skipManagerSteps): void
    {
        foreach ($instance->steps()->where('status', StepStatus::Waiting)->get() as $step) {
            if ($skipManagerSteps && $step->approver_kind === ApproverKind::DepartmentManager) {
                $step->forceFill(['status' => StepStatus::Skipped, 'skip_reason' => 'submitted_on_behalf'])->save();
                $this->event($instance, $step, ApprovalEventType::Skipped, $instance->submitted_by_user_id, meta: ['reason' => 'submitted_on_behalf']);

                continue;
            }

            $assignment = $this->resolve($instance, $step, $requester);

            if ($assignment === null) {
                // V29: no manager of the requester's own department (or it is the requester): straight to HR.
                $step->forceFill(['status' => StepStatus::Skipped, 'skip_reason' => 'no_department_manager'])->save();
                $this->event($instance, $step, ApprovalEventType::Skipped, null, meta: ['reason' => 'no_department_manager']);

                continue;
            }

            $this->assign($step, $assignment, now()->toImmutable());
            $instance->forceFill(['current_position' => $step->position])->save();
            $this->event($instance, $step, ApprovalEventType::Assigned, null, to: $assignment->employee?->id, meta: $this->assignmentMeta($assignment));
            $this->dispatchAfterCommit([new StepActivated($step->id)]);

            return;
        }

        $instance->forceFill(['status' => InstanceStatus::Approved, 'current_position' => null, 'finished_at' => now()])->save();
        $this->subjectOf($instance)->onFinalApproval($instance);
        $this->dispatchAfterCommit([new InstanceApproved($instance->id)]);
    }

    /**
     * Resolves the approver of a step at activation. A manager step: the requester's own department manager, or null
     * (the step is skipped, V29). A role step: the role, else HR / the Deputy (V29); if nobody is eligible any more,
     * the last resort, so an earlier decision never fails (E2).
     */
    private function resolve(ApprovalInstance $instance, ApprovalInstanceStep $step, Employee $requester): ?Assignment
    {
        $exclusions = $this->resolver->exclusionsFor($instance, $step->position);

        if ($step->approver_kind === ApproverKind::DepartmentManager) {
            return $this->resolver->manager($requester, $exclusions);
        }

        return $this->resolver->role($this->roleOf($step), $requester, $exclusions, now())
            ?? $this->lastResort($instance, $step, $requester);
    }

    /**
     * Nobody is eligible with the E1 exclusions: HR, or per V29 the Deputy CEO, with only the submitter excluded
     * (owner decision, meta reason no_other_approver; never the CEO). If even that finds nobody, the step goes to
     * HR anyway (the previous decision can't be undone) and the problem is reported.
     */
    private function lastResort(ApprovalInstance $instance, ApprovalInstanceStep $step, Employee $requester): Assignment
    {
        $assignment = $this->resolver->lastResortRole($requester, $this->resolver->submitterExclusions($instance), now());

        if ($assignment !== null) {
            return $assignment;
        }

        report(new LogicException("Approval step {$step->id} of instance {$instance->id}: no active HR or Deputy CEO user can decide it."));

        return Assignment::role(Role::Hr->value, 'no_eligible_approver');
    }

    private function assign(ApprovalInstanceStep $step, Assignment $assignment, CarbonImmutable $activatedAt, ?int $escalationLevel = null): void
    {
        $escalates = $assignment->employee !== null && $step->escalate_after_working_days !== null;

        $step->forceFill([
            'status' => StepStatus::Pending,
            'assigned_employee_id' => $assignment->employee?->id,
            'assigned_department_id' => $assignment->departmentId,
            'assigned_role' => $assignment->role,
            'escalation_level' => $escalationLevel ?? $step->escalation_level,
            'activated_at' => $activatedAt,
            'remind_at' => $this->deadline($activatedAt, $step->reminder_after_working_days),
            'escalate_at' => $escalates ? $this->deadline($activatedAt, $step->escalate_after_working_days) : null,
            'reminded_at' => null,
        ])->save();
    }

    /**
     * Escalation or rerouting of a pending manager step to $assignment; restarts its clock.
     *
     * @param  array<string, string>  $extraMeta
     */
    private function moveStep(ApprovalInstanceStep $step, ApprovalEventType $type, Assignment $assignment, ?int $escalationLevel, array $extraMeta): void
    {
        $instance = $step->instance;
        $from = $step->assigned_employee_id;

        $this->assign($step, $assignment, now()->toImmutable(), $escalationLevel);

        $meta = $this->assignmentMeta($assignment);
        $this->event($instance, $step, $type, null, from: $from, to: $assignment->employee?->id, meta: [...($meta ?? []), ...$extraMeta]);
        $this->event($instance, $step, ApprovalEventType::Assigned, null, to: $assignment->employee?->id, meta: $meta);

        $this->dispatchAfterCommit(array_values(array_filter([
            $type === ApprovalEventType::Escalated ? new StepEscalated($step->id) : null,
            new StepActivated($step->id),
        ])));
    }

    /** @return list<string> employees this step was escalated away from */
    private function escalatedAwayFrom(ApprovalInstanceStep $step): array
    {
        return array_values(array_filter(
            ApprovalEvent::query()
                ->where('approval_instance_step_id', $step->id)
                ->where('type', ApprovalEventType::Escalated)
                ->pluck('from_employee_id')
                ->all(),
            is_string(...),
        ));
    }

    /** Pending step of a pending instance, with the instance row locked (FOR UPDATE SKIP LOCKED: busy → null). */
    private function lockStepOfPendingInstance(string $stepId): ?ApprovalInstanceStep
    {
        $step = ApprovalInstanceStep::query()->find($stepId);

        if ($step === null) {
            return null;
        }

        $instance = ApprovalInstance::query()->whereKey($step->approval_instance_id)
            ->where('status', InstanceStatus::Pending)
            ->lock('for update skip locked')
            ->first();

        if ($instance === null) {
            return null;
        }

        $step->refresh();

        if ($step->status !== StepStatus::Pending) {
            return null;
        }

        $step->setRelation('instance', $instance);

        return $step;
    }

    private function lockedManagerStep(string $stepId): ?ApprovalInstanceStep
    {
        $step = $this->lockStepOfPendingInstance($stepId);

        return $step?->approver_kind === ApproverKind::DepartmentManager ? $step : null;
    }

    /**
     * Submission check (E2), predicting activation: with the E1 exclusions every step must have someone to decide
     * it, else the last resort (HR / CEO, only the requester excluded); 422 only when even that is
     * empty. A step that goes to a role with a single eligible user makes that user an earlier approver for the
     * following steps.
     */
    private function ensureEveryStepHasAnApprover(ApprovalChain $chain, Employee $requester, ?User $onBehalfManager): void
    {
        $exclusions = $onBehalfManager === null ? new Exclusions : (new Exclusions)->with($onBehalfManager->id, $onBehalfManager->employee_id);

        foreach ($chain->steps as $step) {
            if ($step->approver_kind === ApproverKind::DepartmentManager) {
                if ($onBehalfManager !== null) {
                    continue;
                }

                $assignment = $this->resolver->manager($requester, $exclusions);

                if ($assignment === null) {
                    continue; // V29: skipped at activation (no own-department manager), the HR step decides
                }
            } else {
                $assignment = $this->resolver->role($this->roleOf($step), $requester, $exclusions, now());
            }

            // Same last resort as at activation: only when not even HR / the Deputy (requester and on-behalf submitter
            // excluded, G-26; never the CEO, V29) exist.
            $assignment ??= $this->resolver->lastResortRole($requester, $onBehalfManager === null ? null : (new Exclusions)->with($onBehalfManager->id, $onBehalfManager->employee_id), now());

            if ($assignment === null) {
                throw ValidationException::withMessages(['request' => __('workflow.no_eligible_approver')]);
            }

            if ($assignment->employee !== null) {
                $exclusions = $exclusions->with(null, $assignment->employee->id);
            } elseif ($assignment->role !== null) {
                $candidates = $this->resolver->roleCandidates($assignment->role, $requester, $exclusions)->limit(2)->get();
                $only = $candidates->count() === 1 ? $candidates->first() : null;

                if ($only instanceof User) {
                    $exclusions = $exclusions->with($only->id, $only->employee_id);
                }
            }
        }
    }

    /** A role step always has its role (database CHECK constraint). */
    private function roleOf(ApprovalInstanceStep|ApprovalChainStep $step): string
    {
        return $step->approver_role ?? throw new LogicException("Role step {$step->id} has no approver_role.");
    }

    private function skipOpenSteps(ApprovalInstance $instance, string $reason): void
    {
        $instance->steps()
            ->whereIn('status', [StepStatus::Waiting, StepStatus::Pending])
            ->update(['status' => StepStatus::Skipped, 'skip_reason' => $reason, 'remind_at' => null, 'escalate_at' => null, 'updated_at' => now()]);
    }

    private function deadline(CarbonImmutable $from, ?int $workingDays): ?CarbonInterface
    {
        if ($workingDays === null || $workingDays < 1) {
            return null;
        }

        try {
            return $this->calendar->addWorkingDays($from, $workingDays)->setTimeFrom($from);
        } catch (NoWorkingDayFound $e) {
            report($e); // no reminder / escalation rather than a failed decision

            return null;
        }
    }

    private function lockInstance(string $instanceId): ApprovalInstance
    {
        return ApprovalInstance::query()->whereKey($instanceId)->lockForUpdate()->firstOrFail();
    }

    private function subjectOf(ApprovalInstance $instance): Approvable
    {
        $subject = $instance->subject;

        if (! $subject instanceof Approvable) {
            throw new LogicException("The subject of approval instance {$instance->id} does not implement Approvable.");
        }

        return $subject;
    }

    /** @return array<string, mixed>|null */
    private function assignmentMeta(Assignment $assignment): ?array
    {
        $meta = array_filter([
            'role' => $assignment->role,
            'department_id' => $assignment->departmentId,
            'reason' => $assignment->reason,
        ], fn (?string $value): bool => $value !== null);

        return $meta === [] ? null : $meta;
    }

    /** @param  array<string, mixed>|null  $meta */
    private function event(
        ApprovalInstance $instance,
        ?ApprovalInstanceStep $step,
        ApprovalEventType $type,
        ?string $actorUserId,
        ?string $onBehalfOf = null,
        ?string $from = null,
        ?string $to = null,
        ?string $note = null,
        ?array $meta = null,
    ): void {
        ApprovalEvent::query()->create([
            'approval_instance_id' => $instance->id,
            'approval_instance_step_id' => $step?->id,
            'type' => $type,
            'actor_user_id' => $actorUserId,
            'on_behalf_of_employee_id' => $onBehalfOf,
            'from_employee_id' => $from,
            'to_employee_id' => $to,
            'note' => $note,
            'meta' => $meta,
            'occurred_at' => now(),
        ]);
    }

    /**
     * Events reach listeners only once the outermost transaction commits (never for a rolled-back change).
     *
     * @param  list<object>  $events
     */
    private function dispatchAfterCommit(array $events): void
    {
        foreach ($events as $event) {
            DB::afterCommit(fn () => event($event));
        }
    }
}
