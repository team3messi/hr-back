<?php

declare(strict_types=1);

namespace Modules\Correspondence\Actions;

use Modules\Calendar\Services\WorkCalendar;
use Modules\Correspondence\Enums\CorrespondenceStatus;
use Modules\Correspondence\Models\Correspondence;
use Modules\Correspondence\Services\CorrespondenceAccess;
use Modules\Correspondence\Services\CorrespondenceNotifier;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;

/**
 * CO6, daily: (1) the active assignees of an open letter due on the next working day get one reminder; (2) every
 * overdue open letter goes to HR once a day until closed. Never to a person the letter concerns; confidential letters
 * carry the generic text (CorrespondenceNotifier). Returns the number of letters notified.
 */
final readonly class SendCorrespondenceReminders
{
    public function __construct(private WorkCalendar $calendar, private CorrespondenceAccess $access, private CorrespondenceNotifier $notifier) {}

    public function handle(): int
    {
        $today = now()->startOfDay();
        $nextWorkingDay = $this->calendar->addWorkingDays($today, 1)->toDateString();
        $sent = 0;

        $due = Correspondence::query()->where('status', '!=', CorrespondenceStatus::Closed)->whereNull('last_due_reminder_at')
            ->whereNotNull('due_on')->whereBetween('due_on', [$today->toDateString(), $nextWorkingDay])
            ->with('activeAssignees.user')->orderBy('id')->get();

        foreach ($due as $letter) {
            $users = $letter->activeAssignees->map(fn ($a): User => $a->user)
                ->reject(fn (User $u): bool => $this->access->concerns($letter, $u->employee_id));
            $this->notifier->send($letter, $users, 'correspondence_due_soon');
            $letter->forceFill(['last_due_reminder_at' => now()])->save();
            $sent++;
        }

        $overdue = Correspondence::query()->where('status', '!=', CorrespondenceStatus::Closed)
            ->whereNotNull('due_on')->where('due_on', '<', $today->toDateString())
            ->where(fn ($q) => $q->whereNull('last_overdue_notice_at')->orWhere('last_overdue_notice_at', '<', $today))
            ->orderBy('id')->get();

        if ($overdue->isEmpty()) {
            return $sent;
        }

        $hr = User::query()->permission(Permission::CorrespondenceManage->value)->where('is_active', true)->get();

        foreach ($overdue as $letter) {
            $this->notifier->send($letter, $hr->reject(fn (User $u): bool => $this->access->concerns($letter, $u->employee_id)), 'correspondence_overdue');
            $letter->forceFill(['last_overdue_notice_at' => now()])->save();
            $sent++;
        }

        return $sent;
    }
}
