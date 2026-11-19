<?php

declare(strict_types=1);

namespace Modules\Complaints\Notifications;

use Illuminate\Support\Facades\DB;
use Modules\Complaints\Contracts\ComplaintVisibility;
use Modules\Complaints\Enums\ComplaintEvent;
use Modules\Complaints\Models\Complaint;
use Modules\Identity\Models\User;
use Modules\Notifications\NotificationMessage;
use Modules\Notifications\Notifier;

/**
 * Complaint notifications are CONTENT-FREE (plan §3): only "a complaint needs your attention" + a link to the
 * complaint, never its subject, number, names or level, in-app, by email or push alike. Recipients come ONLY from
 * ComplaintVisibility::recipients(); the user who caused the event is never notified about it.
 */
final readonly class ComplaintNotifier
{
    public const string SUBJECT_TYPE = 'complaint';

    public function __construct(
        private ComplaintVisibility $visibility,
        private Notifier $notifier,
    ) {}

    /**
     * @param  ComplaintEvent|null  $recipientsOf  take the recipients of another event (e.g. every current handler
     *                                             for an internal note) while keeping $event's text
     */
    public function notify(Complaint $complaint, ComplaintEvent $event, ?string $actorUserId = null, ?ComplaintEvent $recipientsOf = null): void
    {
        $recipients = array_values(array_filter(
            $this->visibility->recipients($complaint, $recipientsOf ?? $event),
            fn (User $user): bool => $user->id !== $actorUserId,
        ));

        if ($recipients === []) {
            return;
        }

        $this->notifier->send($recipients, new NotificationMessage(
            kind: 'complaint_'.$event->value,
            titleKey: "complaints.notifications.{$event->value}.title",
            bodyKey: "complaints.notifications.{$event->value}.body",
            subjectType: self::SUBJECT_TYPE,
            subjectId: $complaint->id,
            urlPath: '/complaints/'.$complaint->id,
        ));
    }

    /**
     * After a forward, raise, reassignment or escalation: in-app notifications about this complaint are removed from
     * everyone who can no longer open it, so an earlier handler keeps no badge or link (plan §1 "earlier handlers lose
     * access, counts and notifications at once"). Returns how many were removed.
     */
    public function purgeStale(Complaint $complaint): int
    {
        $rows = DB::table('notifications')
            ->where('notifiable_type', (new User)->getMorphClass())
            ->whereRaw("data->>'subject_type' = ?", [self::SUBJECT_TYPE])
            ->whereRaw("data->>'subject_id' = ?", [$complaint->id])
            ->get(['id', 'notifiable_id']);

        $stale = [];
        $users = User::query()->whereKey($rows->pluck('notifiable_id')->unique()->all())->get()->keyBy('id');

        foreach ($rows as $row) {
            $user = $users->get($row->notifiable_id);

            if (! $user instanceof User || ! $this->visibility->canSee($user, $complaint)) {
                $stale[] = $row->id;
            }
        }

        return $stale === [] ? 0 : DB::table('notifications')->whereIn('id', $stale)->delete();
    }
}
