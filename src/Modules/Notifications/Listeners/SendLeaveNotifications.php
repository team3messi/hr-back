<?php

declare(strict_types=1);

namespace Modules\Notifications\Listeners;

use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Leave\Events\LeaveAttachmentMissing;
use Modules\Leave\Events\LeaveCancelled;
use Modules\Leave\Events\LeaveRecorded;
use Modules\Leave\Events\LeaveRefunded;
use Modules\Leave\Models\LeaveRequest;
use Modules\Notifications\NotificationMessage;
use Modules\Notifications\Notifier;
use Modules\Notifications\StepApprovers;
use Modules\Organization\Models\Department;
use Modules\Workflow\Enums\StepStatus;
use Modules\Workflow\Models\ApprovalInstance;
use Modules\Workflow\Models\ApprovalInstanceStep;

/**
 * Leave notifications (W2's Leave events, all dispatched after commit):
 *  - LeaveRecorded (E13: HR recorded leave, approved at once) → the employee, and their current department
 *    manager (the nearest manager up the tree who is not the employee).
 *  - LeaveCancelled (R16: approved leave cancelled before it starts) → active hr users, except the canceller.
 *  - LeaveRefunded (E4: days refunded because they became a holiday / weekend) → the employee and hr users.
 *  - LeaveAttachmentMissing (E5) → the requester ("upload the document") and the waiting step's HR approvers
 *    ("final approval is blocked").
 * Privacy (E5, E8): a manager's text never contains the leave reason, and shows "leave" instead of the type
 * name when the type is restricted (sick, maternity: attachment_restricted).
 */
final readonly class SendLeaveNotifications
{
    public function __construct(
        private Notifier $notifier,
        private StepApprovers $approvers,
    ) {}

    public function recorded(LeaveRecorded $event): void
    {
        $leave = $this->leave($event->leaveRequestId);

        if (! $leave instanceof LeaveRequest) {
            return;
        }

        $this->notifier->send($this->employeeUser($leave), $this->message($leave, 'leave_recorded', 'employee'));

        $manager = $this->currentManagerOf($leave->employee);

        if ($manager?->user instanceof User) {
            $this->notifier->send([$manager->user], $this->message($leave, 'leave_recorded', 'manager', forManager: true));
        }
    }

    public function cancelled(LeaveCancelled $event): void
    {
        $leave = $this->leave($event->leaveRequestId);

        if (! $leave instanceof LeaveRequest) {
            return;
        }

        $hr = array_filter($this->hrUsers(), fn (User $user): bool => $user->id !== $event->cancelledByUserId);

        $this->notifier->send($hr, $this->message($leave, 'leave_cancelled', 'hr'));
    }

    public function refunded(LeaveRefunded $event): void
    {
        $leave = $this->leave($event->leaveRequestId);

        if (! $leave instanceof LeaveRequest) {
            return;
        }

        $extra = [
            'amount' => rtrim(rtrim(number_format($event->amount, 2, '.', ''), '0'), '.'),
            'dates' => implode('، ', $event->dates),
        ];
        $why = ['why' => 'notifications.leave_refunded.reasons.'.($event->reason === 'weekend' ? 'weekend' : 'holiday')];

        $this->notifier->send(
            [...$this->employeeUser($leave), ...$this->hrUsers()],
            $this->message($leave, 'leave_refunded', 'all', extraParams: $extra, translatedParams: $why),
        );
    }

    public function attachmentMissing(LeaveAttachmentMissing $event): void
    {
        $leave = $this->leave($event->leaveRequestId);

        if (! $leave instanceof LeaveRequest) {
            return;
        }

        $this->notifier->send($this->employeeUser($leave), $this->message($leave, 'leave_attachment_missing', 'requester'));

        $step = $this->pendingStep($leave);

        if ($step instanceof ApprovalInstanceStep) {
            $this->notifier->send($this->approvers->of($step), $this->message($leave, 'leave_attachment_missing', 'approver'));
        }
    }

    private function leave(string $id): ?LeaveRequest
    {
        return LeaveRequest::query()->with(['employee.user', 'employee.department', 'leaveType'])->find($id);
    }

    /** @return list<User> */
    private function employeeUser(LeaveRequest $leave): array
    {
        $user = $leave->employee->user;

        return $user instanceof User ? [$user] : [];
    }

    /** @return list<User> */
    private function hrUsers(): array
    {
        return array_values(User::role(Role::Hr->value)->where('is_active', true)->get()->all());
    }

    /** The nearest manager up the department tree who is not the employee themselves. */
    private function currentManagerOf(Employee $employee): ?Employee
    {
        $department = $employee->department;
        $visited = [];

        while ($department instanceof Department && ! isset($visited[$department->id])) {
            $visited[$department->id] = true;
            $manager = $department->manager;

            if ($manager instanceof Employee && $manager->id !== $employee->id) {
                return $manager;
            }

            $department = $department->parent;
        }

        return null;
    }

    private function pendingStep(LeaveRequest $leave): ?ApprovalInstanceStep
    {
        $instance = ApprovalInstance::query()
            ->where('subject_type', $leave->getMorphClass())
            ->where('subject_id', $leave->id)
            ->first();

        return $instance?->steps()
            ->where('status', StepStatus::Pending)
            ->with(['instance.requester', 'assignedEmployee.user'])
            ->first();
    }

    /**
     * @param  array<string, string>  $extraParams
     * @param  array<string, string>  $translatedParams
     */
    private function message(LeaveRequest $leave, string $kind, string $audience, bool $forManager = false, array $extraParams = [], array $translatedParams = []): NotificationMessage
    {
        // E8: managers see "leave", not the type, for restricted types (sick, maternity).
        $hideType = $forManager && $leave->leaveType->attachment_restricted;

        return new NotificationMessage(
            kind: $kind,
            titleKey: "notifications.{$kind}.{$audience}.title",
            bodyKey: "notifications.{$kind}.{$audience}.body",
            params: ['from' => $leave->starts_on->toDateString(), 'to' => $leave->ends_on->toDateString(), ...$extraParams],
            translatedParams: $hideType ? ['type' => 'notifications.leave_generic', ...$translatedParams] : $translatedParams,
            localizedParams: [
                ...($hideType ? [] : ['type' => ['ar' => $leave->leaveType->name_ar, 'en' => $leave->leaveType->name_en]]),
                'requester' => ['ar' => $leave->employee->full_name_ar, 'en' => $leave->employee->full_name_en],
            ],
            subjectType: $leave->getMorphClass(),
            subjectId: $leave->id,
            urlPath: SendWorkflowNotifications::requestPath($leave->getMorphClass(), $leave->id),
        );
    }
}
