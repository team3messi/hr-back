<?php

declare(strict_types=1);

namespace Modules\Clearance\Listeners;

use Modules\Clearance\Events\ClearanceCompleted;
use Modules\Clearance\Events\ClearanceOpened;
use Modules\Clearance\Events\ClearanceReminderDue;
use Modules\Clearance\Models\Clearance;
use Modules\Clearance\Services\ClearanceAccess;
use Modules\Notifications\NotificationMessage;
use Modules\Notifications\Notifier;

/**
 * Clearance notifications (§3.6) to those who may act on it (HR; the CEO / the Deputy only under C1), never the
 * subject. The employee's name only: no item, custody or case detail.
 */
final readonly class SendClearanceNotifications
{
    public function __construct(private Notifier $notifier, private ClearanceAccess $access) {}

    public function opened(ClearanceOpened $event): void
    {
        $this->send($event->clearanceId, 'clearance_opened');
    }

    public function completed(ClearanceCompleted $event): void
    {
        $this->send($event->clearanceId, 'clearance_completed');
    }

    public function reminder(ClearanceReminderDue $event): void
    {
        $this->send($event->clearanceId, 'clearance_reminder');
    }

    private function send(string $clearanceId, string $kind): void
    {
        $clearance = Clearance::query()->with('employee')->find($clearanceId);

        if (! $clearance instanceof Clearance) {
            return;
        }

        $this->notifier->send($this->access->actors($clearance), new NotificationMessage(
            kind: $kind,
            titleKey: "clearance.notifications.{$kind}.title",
            bodyKey: "clearance.notifications.{$kind}.body",
            params: ['employee' => $clearance->employee->full_name_ar],
            subjectType: 'clearance',
            subjectId: $clearance->id,
            urlPath: '/clearances/'.$clearance->id,
        ));
    }
}
