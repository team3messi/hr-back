<?php

declare(strict_types=1);

namespace Modules\Notifications\Providers;

use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\Event;
use Modules\Attendance\Events\DayIncomplete;
use Modules\Attendance\Events\EmployeeAbsent;
use Modules\Attendance\Events\LatenessThresholdExceeded;
use Modules\Calendar\Events\ScheduleOverrideDecided;
use Modules\Calendar\Events\ScheduleOverridePending;
use Modules\Circulars\Events\CircularAckReminder;
use Modules\Circulars\Events\CircularPublished;
use Modules\Circulars\Events\CircularWithdrawn;
use Modules\Contracts\Events\RenewalNotice;
use Modules\Custody\Events\DamagedReturnDecided;
use Modules\Custody\Events\DamagedReturnRecorded;
use Modules\Custody\Events\InventoryCountDue;
use Modules\Custody\Events\InventoryCountOverdue;
use Modules\Custody\Events\InventoryCountReminder;
use Modules\DepartmentReports\Events\DepartmentReminderDue;
use Modules\DepartmentReports\Events\DepartmentsEscalated;
use Modules\DepartmentReports\Events\EvaluationAcknowledgmentDue;
use Modules\DepartmentReports\Events\MonthEndAlertDue;
use Modules\Employees\Events\EmployeeTerminated;
use Modules\Identity\Events\AccountStatusChanged;
use Modules\Identity\Events\ProtectedRolesChanged;
use Modules\Leave\Events\LeaveAttachmentMissing;
use Modules\Leave\Events\LeaveCancelled;
use Modules\Leave\Events\LeaveRecorded;
use Modules\Leave\Events\LeaveRefunded;
use Modules\Leave\Events\YearEndChoiceDue;
use Modules\Leave\Events\YearEndPayoutDecided;
use Modules\Memos\Events\IssueStatusChanged;
use Modules\Notifications\Listeners\QueueWebPush;
use Modules\Notifications\Listeners\RemovePushOnDeactivation;
use Modules\Notifications\Listeners\SendAttendanceNotifications;
use Modules\Notifications\Listeners\SendCommunicationNotifications;
use Modules\Notifications\Listeners\SendCustodyNotifications;
use Modules\Notifications\Listeners\SendDelegationNotifications;
use Modules\Notifications\Listeners\SendFaultReportNotifications;
use Modules\Notifications\Listeners\SendLeaveNotifications;
use Modules\Notifications\Listeners\SendPerformanceNotifications;
use Modules\Notifications\Listeners\SendScheduleOverrideNotifications;
use Modules\Notifications\Listeners\SendStoreNotifications;
use Modules\Notifications\Listeners\SendWorkflowNotifications;
use Modules\Notifications\Push\PushSender;
use Modules\Notifications\Push\WebPushSender;
use Modules\Performance\Events\EvaluationCommented;
use Modules\Performance\Events\EvaluationReopened;
use Modules\Performance\Events\EvaluationResponded;
use Modules\Performance\Events\EvaluationSubmitted;
use Modules\Requests\Events\FaultReportStatusChanged;
use Modules\Requests\Events\FaultReportSubmitted;
use Modules\Shared\Providers\ModuleServiceProvider;
use Modules\Store\Events\HandoverAcknowledgmentDue;
use Modules\Store\Events\HandoverRecorded;
use Modules\Store\Events\ItemRequestReadyForHandover;
use Modules\Store\Events\StockBelowMinimum;
use Modules\Workflow\Events\DelegationCreated;
use Modules\Workflow\Events\DelegationRevoked;
use Modules\Workflow\Events\InstanceApproved;
use Modules\Workflow\Events\InstanceCancelled;
use Modules\Workflow\Events\InstanceRejected;
use Modules\Workflow\Events\StepActivated;
use Modules\Workflow\Events\StepDecided;
use Modules\Workflow\Events\StepEscalated;
use Modules\Workflow\Events\StepReminded;

/**
 * In-app + email notifications. Reacts to other modules' events only (no module calls it directly).
 */
final class NotificationsServiceProvider extends ModuleServiceProvider
{
    public function register(): void
    {
        $this->app->bind(PushSender::class, WebPushSender::class);
    }

    public function boot(): void
    {
        // Every in-app notification is also sent as Web Push (queued) to the user's subscriptions.
        Event::listen(NotificationSent::class, [QueueWebPush::class, 'handle']);
        Event::listen(MonthEndAlertDue::class, [SendPerformanceNotifications::class, 'monthEnd']);
        Event::listen(DepartmentReminderDue::class, [SendPerformanceNotifications::class, 'reminder']);
        Event::listen(DepartmentsEscalated::class, [SendPerformanceNotifications::class, 'escalated']);
        Event::listen(EvaluationAcknowledgmentDue::class, [SendPerformanceNotifications::class, 'acknowledgmentDue']);
        Event::listen(EvaluationSubmitted::class, [SendPerformanceNotifications::class, 'submitted']);
        Event::listen(EvaluationCommented::class, [SendPerformanceNotifications::class, 'commented']);
        Event::listen(EvaluationResponded::class, [SendPerformanceNotifications::class, 'responded']);
        Event::listen(EvaluationReopened::class, [SendPerformanceNotifications::class, 'reopened']);

        parent::boot();

        Event::listen(FaultReportSubmitted::class, [SendFaultReportNotifications::class, 'submitted']);
        Event::listen(FaultReportStatusChanged::class, [SendFaultReportNotifications::class, 'statusChanged']);

        Event::listen(ItemRequestReadyForHandover::class, [SendStoreNotifications::class, 'readyForHandover']);
        Event::listen(HandoverRecorded::class, [SendStoreNotifications::class, 'handoverRecorded']);
        Event::listen(StockBelowMinimum::class, [SendStoreNotifications::class, 'stockBelowMinimum']);
        Event::listen(InventoryCountDue::class, [SendStoreNotifications::class, 'countDue']);
        Event::listen(InventoryCountReminder::class, [SendStoreNotifications::class, 'countReminder']);
        Event::listen(InventoryCountOverdue::class, [SendStoreNotifications::class, 'countOverdue']);
        Event::listen(EmployeeTerminated::class, [SendStoreNotifications::class, 'employeeTerminated']);

        Event::listen(EmployeeAbsent::class, [SendAttendanceNotifications::class, 'absent']);
        Event::listen(DayIncomplete::class, [SendAttendanceNotifications::class, 'incomplete']);
        Event::listen(LatenessThresholdExceeded::class, [SendAttendanceNotifications::class, 'latenessExceeded']);

        Event::listen(LeaveRecorded::class, [SendLeaveNotifications::class, 'recorded']);
        Event::listen(LeaveCancelled::class, [SendLeaveNotifications::class, 'cancelled']);
        Event::listen(LeaveRefunded::class, [SendLeaveNotifications::class, 'refunded']);
        Event::listen(LeaveAttachmentMissing::class, [SendLeaveNotifications::class, 'attachmentMissing']);
        Event::listen(YearEndChoiceDue::class, [SendLeaveNotifications::class, 'yearEndDue']);
        Event::listen(YearEndPayoutDecided::class, [SendLeaveNotifications::class, 'yearEndDecided']);

        Event::listen(StepActivated::class, [SendWorkflowNotifications::class, 'stepActivated']);
        Event::listen(StepDecided::class, [SendWorkflowNotifications::class, 'stepDecided']); // intermediate progress
        // Custody returns, department counts and handover reminders (notifications build, 2026-11-24).
        Event::listen(DamagedReturnRecorded::class, [SendCustodyNotifications::class, 'damagedReturnRecorded']);
        Event::listen(DamagedReturnDecided::class, [SendCustodyNotifications::class, 'damagedReturnDecided']);
        Event::listen(HandoverAcknowledgmentDue::class, [SendCustodyNotifications::class, 'handoverDue']);
        Event::listen(StepReminded::class, [SendWorkflowNotifications::class, 'stepReminded']);
        Event::listen(StepEscalated::class, [SendWorkflowNotifications::class, 'stepEscalated']);
        Event::listen(InstanceApproved::class, [SendWorkflowNotifications::class, 'instanceApproved']);
        Event::listen(InstanceRejected::class, [SendWorkflowNotifications::class, 'instanceRejected']);
        Event::listen(InstanceCancelled::class, [SendWorkflowNotifications::class, 'instanceCancelled']);

        Event::listen(CircularPublished::class, [SendCommunicationNotifications::class, 'circularPublished']);
        Event::listen(CircularWithdrawn::class, [SendCommunicationNotifications::class, 'circularWithdrawn']);
        Event::listen(CircularAckReminder::class, [SendCommunicationNotifications::class, 'circularAckReminder']);
        Event::listen(RenewalNotice::class, [SendCommunicationNotifications::class, 'renewal']);
        Event::listen(IssueStatusChanged::class, [SendCommunicationNotifications::class, 'issueStatusChanged']);
        // #18: schedule overrides waiting for a second person, and delegations.
        Event::listen(ScheduleOverridePending::class, [SendScheduleOverrideNotifications::class, 'pending']);
        Event::listen(ScheduleOverrideDecided::class, [SendScheduleOverrideNotifications::class, 'decided']);
        Event::listen(DelegationCreated::class, [SendDelegationNotifications::class, 'created']);
        Event::listen(DelegationRevoked::class, [SendDelegationNotifications::class, 'revoked']);
        Event::listen(AccountStatusChanged::class, [RemovePushOnDeactivation::class, 'handle']);
        Event::listen(ProtectedRolesChanged::class, [SendCommunicationNotifications::class, 'seatFilled']);
    }

    protected function modulePath(): string
    {
        return dirname(__DIR__);
    }
}
