<?php

declare(strict_types=1);

namespace Modules\Employees\Listeners;

use Modules\Employees\Actions\DecideTerminationRequest;
use Modules\Employees\Enums\TerminationRequestStatus;
use Modules\Employees\Events\TerminationRequestDecided;
use Modules\Employees\Events\TerminationRequested;
use Modules\Employees\Models\EmployeeTerminationRequest;
use Modules\Identity\Enums\Role;
use Modules\Identity\Events\ProtectedRolesChanged;
use Modules\Identity\Models\User;
use Modules\Identity\Services\SeatBacklogNotice;
use Modules\Notifications\NotificationMessage;
use Modules\Notifications\Notifier;

/**
 * V19: submission → the active CEO and Deputy CEO (never the subject); decision → the requester. No reason text.
 * V20: a newly filled executive seat → its holder gets the count of requests waiting for them.
 */
final readonly class NotifyTerminationRequests
{
    public function __construct(private Notifier $notifier, private SeatBacklogNotice $seats) {}

    /** V20: a filled CEO / Deputy CEO seat → the new holder hears how many termination requests wait for them. */
    public function seatFilled(ProtectedRolesChanged $event): void
    {
        $filled = $this->seats->filledSeat($event);

        if ($filled === null) {
            return;
        }

        $count = EmployeeTerminationRequest::query()->with('employee.user')->where('status', TerminationRequestStatus::Pending)->get()
            ->filter(fn (EmployeeTerminationRequest $r): bool => DecideTerminationRequest::mayDecide($filled['holder'], $r))->count();

        $this->seats->send($filled['holder'], $filled['seat'], 'employees.seat_backlog_terminations', $count, 'employees.notifications.seat_backlog_terminations', '/termination-requests');
    }

    public function submitted(TerminationRequested $event): void
    {
        $request = EmployeeTerminationRequest::query()->with(['employee', 'requestedBy'])->find($event->requestId);

        if (! $request instanceof EmployeeTerminationRequest) {
            return;
        }

        $recipients = User::role([Role::Ceo->value, Role::DeputyCeo->value])->where('is_active', true)->get()
            ->reject(fn (User $u): bool => $u->employee_id !== null && $u->employee_id === $request->employee_id);

        $this->notifier->send($recipients, new NotificationMessage(
            kind: 'employees.termination_requested',
            titleKey: 'employees.notifications.termination_requested.title',
            bodyKey: 'employees.notifications.termination_requested.body',
            params: [
                'requester' => $request->requestedBy->name,
                'employee' => $request->employee->translatedName(),
                'date' => $request->terminated_at->toDateString(),
            ],
            subjectType: 'termination_request',
            subjectId: $request->id,
            urlPath: '/termination-requests',
        ));
    }

    public function decided(TerminationRequestDecided $event): void
    {
        $request = EmployeeTerminationRequest::query()->with(['employee', 'requestedBy'])->find($event->requestId);

        if (! $request instanceof EmployeeTerminationRequest || ! in_array($request->status, [TerminationRequestStatus::Approved, TerminationRequestStatus::Rejected], true)) {
            return;
        }

        $decider = $request->decided_by_user_id === null ? null : User::query()->find($request->decided_by_user_id);

        $this->notifier->send([$request->requestedBy], new NotificationMessage(
            kind: 'employees.termination_decided',
            titleKey: 'employees.notifications.termination_decided.title',
            bodyKey: 'employees.notifications.termination_decided.body',
            params: [
                'employee' => $request->employee->translatedName(),
                'decider' => $decider instanceof User ? $decider->name : '-',
                'decision' => __('employees.termination_decisions.'.$request->status->value),
            ],
            subjectType: 'termination_request',
            subjectId: $request->id,
            urlPath: '/termination-requests',
        ));
    }
}
