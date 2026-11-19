<?php

declare(strict_types=1);

namespace Modules\Notifications\Listeners;

use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Notifications\NotificationMessage;
use Modules\Notifications\Notifier;
use Modules\Requests\Events\FaultReportStatusChanged;
use Modules\Requests\Events\FaultReportSubmitted;
use Modules\Requests\Models\FaultReport;

/**
 * Fault reports (D10): a new report notifies every active user with fault_reports.manage (Administration),
 * except the reporter; a status change notifies the reporter (unless they made the change themselves).
 */
final readonly class SendFaultReportNotifications
{
    public function __construct(private Notifier $notifier) {}

    public function submitted(FaultReportSubmitted $event): void
    {
        $report = FaultReport::query()->with('reporter')->find($event->faultReportId);

        if (! $report instanceof FaultReport) {
            return;
        }

        $recipients = User::permission(Permission::FaultReportsManage->value)
            ->where('is_active', true)
            ->when($report->reported_by_user_id !== null, fn ($query) => $query->whereKeyNot($report->reported_by_user_id))
            ->get();

        $this->notifier->send($recipients, new NotificationMessage(
            kind: 'fault_report.submitted',
            titleKey: 'notifications.fault_report.submitted.title',
            bodyKey: 'notifications.fault_report.submitted.body',
            params: ['item' => $report->item_text],
            localizedParams: ['reporter' => ['ar' => $report->reporter->full_name_ar, 'en' => $report->reporter->full_name_en]],
            subjectType: 'fault_report',
            subjectId: $report->id,
            urlPath: "/fault-reports/{$report->id}",
        ));
    }

    public function statusChanged(FaultReportStatusChanged $event): void
    {
        $report = FaultReport::query()->with('reporter.user')->find($event->faultReportId);
        $reporterUser = $report?->reporter->user;

        if (! $report instanceof FaultReport || ! $reporterUser instanceof User || $reporterUser->id === $event->changedByUserId) {
            return;
        }

        $hasNote = $report->status_note !== null && $report->status_note !== '';

        $this->notifier->send([$reporterUser], new NotificationMessage(
            kind: 'fault_report.status_changed',
            titleKey: 'notifications.fault_report.status_changed.title',
            bodyKey: $hasNote ? 'notifications.fault_report.status_changed.body_with_note' : 'notifications.fault_report.status_changed.body',
            params: ['item' => $report->item_text, 'note' => $report->status_note ?? ''],
            translatedParams: ['status' => $event->to->labelKey()],
            subjectType: 'fault_report',
            subjectId: $report->id,
            urlPath: "/fault-reports/{$report->id}",
        ));
    }
}
