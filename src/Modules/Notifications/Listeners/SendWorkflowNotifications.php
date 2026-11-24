<?php

declare(strict_types=1);

namespace Modules\Notifications\Listeners;

use Illuminate\Notifications\DatabaseNotification;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Notifications\NotificationMessage;
use Modules\Notifications\Notifier;
use Modules\Notifications\StepApprovers;
use Modules\Workflow\Enums\ApprovalEventType;
use Modules\Workflow\Enums\InstanceStatus;
use Modules\Workflow\Enums\RequestType;
use Modules\Workflow\Enums\StepStatus;
use Modules\Workflow\Events\InstanceApproved;
use Modules\Workflow\Events\InstanceCancelled;
use Modules\Workflow\Events\InstanceRejected;
use Modules\Workflow\Events\StepActivated;
use Modules\Workflow\Events\StepDecided;
use Modules\Workflow\Events\StepEscalated;
use Modules\Workflow\Events\StepReminded;
use Modules\Workflow\Models\ApprovalEvent;
use Modules\Workflow\Models\ApprovalInstance;
use Modules\Workflow\Models\ApprovalInstanceStep;

/**
 * Notifications for the approval engine's events (D11, E9, R17, R18):
 *  - StepActivated / StepReminded → the step's approvers: the assigned manager and their active delegate,
 *    or every eligible user of the role step (never the requester nor an earlier approver, D3/E1).
 *  - StepEscalated → the previous approver and the requester (the new approver is told by the StepActivated
 *    that the engine dispatches with every escalation, so nobody gets two messages).
 *  - InstanceApproved / InstanceRejected (with the reason) / InstanceCancelled → the requester and, when
 *    different, the real submitter (D4). A cancellation also tells the approvers of the step that was waiting
 *    (E6, R16), but never the person who cancelled it.
 *  - Submission receipt (the first step activation of a request the requester submitted themself) → the requester:
 *    received, waiting for the step's label. An on-behalf submission already tells the employee
 *    (approval.submitted_on_behalf), and the submitter is the actor: no receipt then. Sent once per request.
 *  - StepDecided (approved, the request still pending) → the requester side: the step it passed and the step it now
 *    waits for (labels only, never the approvers' names); never the person who decided.
 * Messages name the request type and the requester and link to /requests/{morph alias}/{subject_id} in hr-front.
 */
final readonly class SendWorkflowNotifications
{
    public function __construct(
        private Notifier $notifier,
        private StepApprovers $approvers,
    ) {}

    public function stepActivated(StepActivated $event): void
    {
        $step = $this->step($event->stepId);

        if ($step !== null) {
            $this->onBehalf($step->instance);
        }

        if ($step === null || $step->status !== StepStatus::Pending) {
            return;
        }

        $this->notifier->send($this->approversOf($step), $this->message($step->instance, 'approval.step_activated', $step));
        $this->receipt($step);
    }

    /** Intermediate progress: an approved step whose request moves on to the next approver. */
    public function stepDecided(StepDecided $event): void
    {
        $decided = $this->step($event->stepId);

        if ($decided === null || $decided->status !== StepStatus::Approved || $decided->instance->status !== InstanceStatus::Pending) {
            return;
        }

        $next = $decided->instance->steps()->where('status', StepStatus::Pending)->first();

        if (! $next instanceof ApprovalInstanceStep) {
            return; // the last step: InstanceApproved tells the requester side
        }

        $recipients = array_values(array_filter(
            $this->requesterSide($decided->instance),
            fn (User $user): bool => $user->id !== $decided->decided_by_user_id,
        ));
        $message = $this->message($decided->instance, 'approval_progress.advanced', $next);

        $this->notifier->send($recipients, new NotificationMessage(
            kind: $message->kind,
            titleKey: $message->titleKey,
            bodyKey: $message->bodyKey,
            params: $message->params,
            translatedParams: $message->translatedParams,
            localizedParams: [...$message->localizedParams, 'done' => ['ar' => $decided->label_ar, 'en' => $decided->label_en]],
            subjectType: $message->subjectType,
            subjectId: $message->subjectId,
            urlPath: $message->urlPath,
        ));
    }

    /** The submission receipt (once per request, only for a request the requester submitted themself). */
    private function receipt(ApprovalInstanceStep $step): void
    {
        $instance = $step->instance;
        $requester = $instance->requester->user;

        if (! $requester instanceof User || ! $requester->is_active || $instance->submitted_by_user_id !== $requester->id) {
            return;
        }

        if ($instance->steps()->whereNotNull('decided_at')->exists()) {
            return; // not the start of the request
        }

        $alreadyTold = DatabaseNotification::query()
            ->where('type', 'approval_progress.received')
            ->where('notifiable_id', $requester->id)
            ->where('data->subject_id', $instance->subject_id)
            ->exists();

        if (! $alreadyTold) {
            $this->notifier->send([$requester], $this->message($instance, 'approval_progress.received', $step));
        }
    }

    public function stepReminded(StepReminded $event): void
    {
        $step = $this->step($event->stepId);

        if ($step === null || $step->status !== StepStatus::Pending) {
            return;
        }

        $this->notifier->send($this->approversOf($step), $this->message($step->instance, 'approval.step_reminded', $step));
    }

    public function stepEscalated(StepEscalated $event): void
    {
        $step = $this->step($event->stepId);

        if ($step === null) {
            return;
        }

        $escalation = ApprovalEvent::query()
            ->where('approval_instance_step_id', $step->id)
            ->where('type', ApprovalEventType::Escalated)
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->first();

        $previous = $escalation?->from_employee_id === null ? null : Employee::query()->with('user')->find($escalation->from_employee_id);

        if ($previous?->user !== null) {
            $this->notifier->send([$previous->user], $this->message($step->instance, 'approval.escalated_from_you', $step));
        }

        $this->notifier->send($this->requesterSide($step->instance), $this->message($step->instance, 'approval.escalated', $step));
    }

    public function instanceApproved(InstanceApproved $event): void
    {
        $instance = $this->instance($event->instanceId);

        if ($instance === null) {
            return;
        }

        $kind = $instance->request_type === RequestType::AdministrativeNeed ? 'approval.completed' : 'approval.approved';
        $note = $this->lastDecision($instance, StepStatus::Approved)?->note;

        $this->notifier->send($this->requesterSide($instance), $this->message($instance, $kind, note: $note));
    }

    public function instanceRejected(InstanceRejected $event): void
    {
        $instance = $this->instance($event->instanceId);

        if ($instance === null) {
            return;
        }

        $reason = $this->lastDecision($instance, StepStatus::Rejected)?->note;

        $this->notifier->send($this->requesterSide($instance), $this->message($instance, 'approval.rejected', note: $reason));
    }

    public function instanceCancelled(InstanceCancelled $event): void
    {
        $instance = $this->instance($event->instanceId);

        if ($instance === null) {
            return;
        }

        // The requester side, plus the approvers of the step that was waiting when it was cancelled (E6, R16).
        $interruptedApprovers = $instance->steps()
            ->where('status', StepStatus::Skipped)
            ->where('skip_reason', 'cancelled')
            ->whereNotNull('activated_at')
            ->with(['instance.requester', 'assignedEmployee.user'])
            ->get()
            ->flatMap(fn (ApprovalInstanceStep $step): array => $this->approversOf($step))
            ->all();

        $recipients = array_filter(
            [...$this->requesterSide($instance), ...$interruptedApprovers],
            fn (User $user): bool => $user->id !== $instance->cancelled_by_user_id,
        );

        $cancellation = ApprovalEvent::query()
            ->where('approval_instance_id', $instance->id)
            ->where('type', ApprovalEventType::Cancelled)
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->first();
        $kind = ($cancellation?->meta['mode'] ?? null) === 'withdrawn' ? 'approval.withdrawn' : 'approval.cancelled';

        $this->notifier->send($recipients, $this->message($instance, $kind, note: $instance->cancel_reason));
    }

    /**
     * PDF §7-6 (D4): a manager submitted on the employee's behalf → the employee is told once, with the real
     * submitter's name (on the first step activation of the instance; every request type on the engine).
     */
    private function onBehalf(ApprovalInstance $instance): void
    {
        $employeeUser = $instance->requester->user;
        $submitter = $instance->submitter;

        if (! $employeeUser instanceof User || ! $submitter instanceof User || $submitter->is($employeeUser) || ! $employeeUser->is_active) {
            return;
        }

        $alreadyTold = DatabaseNotification::query()
            ->where('type', 'approval.submitted_on_behalf')
            ->where('notifiable_id', $employeeUser->id)
            ->where('data->subject_id', $instance->subject_id)
            ->exists();

        if ($alreadyTold) {
            return;
        }

        $message = $this->message($instance, 'approval.submitted_on_behalf');
        $names = $submitter->employee === null
            ? ['ar' => $submitter->name, 'en' => $submitter->name]
            : ['ar' => $submitter->employee->full_name_ar, 'en' => $submitter->employee->full_name_en];

        $this->notifier->send([$employeeUser], new NotificationMessage(
            kind: $message->kind,
            titleKey: $message->titleKey,
            bodyKey: 'notifications.approval.submitted_on_behalf.body',
            params: $message->params,
            translatedParams: $message->translatedParams,
            localizedParams: [...$message->localizedParams, 'submitter' => $names],
            subjectType: $message->subjectType,
            subjectId: $message->subjectId,
            urlPath: $message->urlPath,
        ));
    }

    /** @return list<User> */
    private function approversOf(ApprovalInstanceStep $step): array
    {
        return $this->approvers->of($step);
    }

    /**
     * The requester's account and, for an on-behalf submission, the submitter's.
     *
     * @return list<User>
     */
    private function requesterSide(ApprovalInstance $instance): array
    {
        return array_values(array_filter(
            [$instance->requester->user, $instance->submitter],
            fn (?User $user): bool => $user instanceof User,
        ));
    }

    private function message(ApprovalInstance $instance, string $kind, ?ApprovalInstanceStep $step = null, ?string $note = null): NotificationMessage
    {
        $hasNote = $note !== null && trim($note) !== '';
        $requester = $instance->requester;
        $localized = ['requester' => ['ar' => $requester->full_name_ar, 'en' => $requester->full_name_en]];

        if ($step !== null) {
            $localized['step'] = ['ar' => $step->label_ar, 'en' => $step->label_en];
        }

        return new NotificationMessage(
            kind: $kind,
            titleKey: "notifications.{$kind}.title",
            bodyKey: "notifications.{$kind}.".($hasNote ? 'body_with_note' : 'body'),
            params: $hasNote ? ['note' => $note] : [],
            translatedParams: ['type' => 'notifications.request_types.'.$instance->request_type->value],
            localizedParams: $localized,
            subjectType: $instance->subject_type, // morph alias, e.g. administrative_need, leave_request
            subjectId: $instance->subject_id,
            urlPath: self::requestPath($instance->subject_type, $instance->subject_id),
        );
    }

    /**
     * hr-front path of a request: /requests/{morph alias}/{id}, e.g. /requests/administrative_need/{id},
     * /requests/leave_request/{id}.
     */
    public static function requestPath(string $subjectType, string $subjectId): string
    {
        return "/requests/{$subjectType}/{$subjectId}";
    }

    private function lastDecision(ApprovalInstance $instance, StepStatus $status): ?ApprovalInstanceStep
    {
        return $instance->steps()->where('status', $status)->reorder()->orderByDesc('position')->first();
    }

    private function step(string $stepId): ?ApprovalInstanceStep
    {
        return ApprovalInstanceStep::query()->with(['instance.requester.user', 'instance.submitter', 'assignedEmployee.user'])->find($stepId);
    }

    private function instance(string $instanceId): ?ApprovalInstance
    {
        return ApprovalInstance::query()->with(['requester.user', 'submitter'])->find($instanceId);
    }
}
