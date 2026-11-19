<?php

declare(strict_types=1);

namespace Modules\Notifications\Providers;

use Illuminate\Support\Facades\Event;
use Modules\Attendance\Events\DayIncomplete;
use Modules\Attendance\Events\EmployeeAbsent;
use Modules\Attendance\Events\LatenessThresholdExceeded;
use Modules\Custody\Events\InventoryCountDue;
use Modules\Custody\Events\InventoryCountOverdue;
use Modules\Custody\Events\InventoryCountReminder;
use Modules\Employees\Events\EmployeeTerminated;
use Modules\Leave\Events\LeaveAttachmentMissing;
use Modules\Leave\Events\LeaveCancelled;
use Modules\Leave\Events\LeaveRecorded;
use Modules\Leave\Events\LeaveRefunded;
use Modules\Notifications\Listeners\SendAttendanceNotifications;
use Modules\Notifications\Listeners\SendFaultReportNotifications;
use Modules\Notifications\Listeners\SendLeaveNotifications;
use Modules\Notifications\Listeners\SendStoreNotifications;
use Modules\Notifications\Listeners\SendWorkflowNotifications;
use Modules\Requests\Events\FaultReportStatusChanged;
use Modules\Requests\Events\FaultReportSubmitted;
use Modules\Shared\Providers\ModuleServiceProvider;
use Modules\Store\Events\HandoverRecorded;
use Modules\Store\Events\ItemRequestReadyForHandover;
use Modules\Store\Events\StockBelowMinimum;
use Modules\Workflow\Events\InstanceApproved;
use Modules\Workflow\Events\InstanceCancelled;
use Modules\Workflow\Events\InstanceRejected;
use Modules\Workflow\Events\StepActivated;
use Modules\Workflow\Events\StepEscalated;
use Modules\Workflow\Events\StepReminded;

/**
 * In-app + email notifications. Reacts to other modules' events only (no module calls it directly).
 */
final class NotificationsServiceProvider extends ModuleServiceProvider
{
    public function boot(): void
    {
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

        Event::listen(StepActivated::class, [SendWorkflowNotifications::class, 'stepActivated']);
        Event::listen(StepReminded::class, [SendWorkflowNotifications::class, 'stepReminded']);
        Event::listen(StepEscalated::class, [SendWorkflowNotifications::class, 'stepEscalated']);
        Event::listen(InstanceApproved::class, [SendWorkflowNotifications::class, 'instanceApproved']);
        Event::listen(InstanceRejected::class, [SendWorkflowNotifications::class, 'instanceRejected']);
        Event::listen(InstanceCancelled::class, [SendWorkflowNotifications::class, 'instanceCancelled']);
    }

    protected function modulePath(): string
    {
        return dirname(__DIR__);
    }
}
