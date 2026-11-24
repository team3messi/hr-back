<?php

declare(strict_types=1);

namespace Modules\Notifications\Listeners;

use Modules\Calendar\Actions\ApproveScheduleOverride;
use Modules\Calendar\Events\ScheduleOverrideDecided;
use Modules\Calendar\Events\ScheduleOverridePending;
use Modules\Calendar\Models\ScheduleOverride;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Notifications\NotificationMessage;
use Modules\Notifications\Notifier;

/**
 * #18: schedule overrides that wait for a second person (H-31 / H-32), in-app + email in each recipient's language.
 *  - pending (a new override, an edit of an applied one, a deletion) → everyone the approve endpoint allows
 *    (ApproveScheduleOverride::mayApprove: schedules.manage, the CEO, the Deputy CEO), never the requester;
 *  - approved / rejected (with the note) / withdrawn → the requester, unless they did it themselves.
 */
final readonly class SendScheduleOverrideNotifications
{
    public function __construct(private Notifier $notifier) {}

    public function pending(ScheduleOverridePending $event): void
    {
        $override = ScheduleOverride::query()->find($event->overrideId);

        if (! $override instanceof ScheduleOverride || ! ApproveScheduleOverride::hasPendingPart($override)) {
            return;
        }

        $candidates = User::permission(Permission::SchedulesManage->value)->where('is_active', true)->get()
            ->merge(User::role([Role::Ceo->value, Role::DeputyCeo->value])->where('is_active', true)->get());
        $approvers = $candidates->unique('id')
            ->filter(fn (User $user): bool => $user->id !== $event->requesterUserId && ApproveScheduleOverride::mayApprove($user, $override))
            ->values();

        $this->notifier->send($approvers, $this->message(
            "schedule_override.pending_{$event->kind}", $override->id, $override->name_ar, $override->name_en, true,
        ));
    }

    public function decided(ScheduleOverrideDecided $event): void
    {
        if ($event->requesterUserId === null || $event->requesterUserId === $event->actorUserId) {
            return; // nobody asked, or the requester did it themselves (e.g. withdrew it)
        }

        $requester = User::query()->find($event->requesterUserId);

        if (! $requester instanceof User) {
            return;
        }

        $this->notifier->send([$requester], $this->message(
            "schedule_override.{$event->outcome}", $event->overrideId, $event->nameAr, $event->nameEn, $event->stillExists,
            $event->outcome === ScheduleOverrideDecided::REJECTED ? $event->note : null,
        ));
    }

    private function message(string $kind, string $id, string $nameAr, ?string $nameEn, bool $exists, ?string $note = null): NotificationMessage
    {
        $hasNote = $note !== null && trim($note) !== '';

        return new NotificationMessage(
            kind: $kind,
            titleKey: "notifications.{$kind}.title",
            bodyKey: "notifications.{$kind}.".($hasNote ? 'body_with_note' : 'body'),
            params: $hasNote ? ['note' => $note] : [],
            localizedParams: ['name' => ['ar' => $nameAr, 'en' => $nameEn]],
            subjectType: 'schedule_override',
            subjectId: $id,
            urlPath: $exists ? '/schedules/overrides/'.$id : '/schedules/overrides',
        );
    }
}
