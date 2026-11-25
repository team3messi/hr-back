<?php

declare(strict_types=1);

namespace Modules\Complaints\Notifications;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Complaints\Contracts\ComplaintVisibility;
use Modules\Complaints\Enums\ComplaintChannel;
use Modules\Complaints\Enums\ComplaintEvent;
use Modules\Complaints\Enums\ComplaintStatus;
use Modules\Complaints\Enums\ViewerRole;
use Modules\Complaints\Models\Complaint;
use Modules\Complaints\Services\ComplaintReference;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Notifications\NotificationMessage;
use Modules\Notifications\Notifier;

/**
 * Complaint notifications are CONTENT-FREE: only "a complaint needs your attention" + a link to the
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

        $this->notifier->send($recipients, $this->message($complaint, $event));
    }

    /**
     * V20 / owner decision #1: a vacant executive seat was just filled, or someone just got the hr role. Tells the new
     * holder, ONCE per complaint, about every open complaint in those channels they can now handle (content-free, like a routing notice). Idempotent: a complaint they were already told about
     * is skipped, so a repeated event sends nothing new. Returns how many notices were sent.
     *
     * @param  list<ComplaintChannel>  $channels
     */
    public function notifyNewSeatHolder(User $holder, array $channels): int
    {
        if (! $holder->is_active || $channels === []) {
            return 0;
        }

        $kind = 'complaint_'.ComplaintEvent::NeedsAttention->value;
        $sent = 0;

        $complaints = Complaint::query()
            ->with(['parties.department', 'routingDepartment', 'complainant', 'disclosures'])
            ->where('status', '!=', ComplaintStatus::Closed->value)
            ->whereIn('channel', array_map(fn (ComplaintChannel $channel): string => $channel->value, $channels))
            ->get();

        foreach ($complaints as $complaint) {
            if ($this->visibility->viewerRole($holder, $complaint) !== ViewerRole::Handler) {
                continue; // a party, the complainant, or not theirs
            }

            $alreadyTold = DB::table('notifications')
                ->where('notifiable_type', $holder->getMorphClass())
                ->where('notifiable_id', $holder->id)
                ->where('type', $kind)
                ->whereRaw("data->>'subject_id' = ?", [$complaint->id])
                ->exists();

            if ($alreadyTold) {
                continue;
            }

            $this->notifier->send([$holder], $this->message($complaint, ComplaintEvent::NeedsAttention));
            $sent++;
        }

        return $sent;
    }

    /**
     * Owner decision #1 + G-18 / H-12: an HR-channel complaint has NO eligible handler. Nobody in HR may be told (an
     * ineligible HR member, e.g. under the accused manager, would tip off the accused's team), so the Deputy CEO gets a
     * content-free "a complaint is waiting" alert: no subject, no complaint id, no link; only the opaque reference the
     * oversight uses (to tell repeated alerts apart). Once per complaint; never a Deputy who is the complainant or a party.
     * RA-3 (2026-11-25): also a complaint left in the CEO channel without an eligible handler (the new CEO is a party and
     * the Deputy is involved). There the Deputy is alerted when they FILED it (their own complaint: nothing leaks), never
     * when they are a party; when no Deputy is alerted, the application log gets a warning with the opaque reference
     * only, so an operator knows a complaint is waiting.
     */
    public function alertUnhandled(Complaint $complaint): void
    {
        if (! in_array($complaint->channel, [ComplaintChannel::Hr, ComplaintChannel::Ceo], true)
            || $this->visibility->recipients($complaint, ComplaintEvent::NeedsAttention) !== []) {
            return;
        }

        $ceoChannel = $complaint->channel === ComplaintChannel::Ceo;
        $alerted = false;

        $kind = 'complaint_'.ComplaintEvent::Unhandled->value;
        $ref = app(ComplaintReference::class)->of($complaint->id);
        $deputies = User::query()->with('employee')->where('is_active', true)
            ->whereHas('roles', fn ($roles) => $roles->where('name', Role::DeputyCeo->value))
            ->get();

        foreach ($deputies as $deputy) {
            $filedIt = $deputy->employee_id === $complaint->complainant_employee_id;

            if ((! $ceoChannel && $filedIt) || $this->visibility->isParty($deputy, $complaint)) {
                continue;
            }

            $alerted = true;

            $already = DB::table('notifications')->where('notifiable_id', $deputy->id)->where('type', $kind)
                ->whereRaw("data->>'subject_id' = ?", [$ref])->exists();

            if (! $already) {
                $this->notifier->send([$deputy], new NotificationMessage(
                    kind: $kind,
                    titleKey: 'complaints.notifications.unhandled.title',
                    bodyKey: 'complaints.notifications.unhandled.body',
                    subjectType: 'complaint_ref',
                    subjectId: $ref,
                    urlPath: null,
                ));
            }
        }

        if ($ceoChannel && ! $alerted) {
            Log::warning('A complaint is waiting without an eligible handler.', ['complaint_ref' => $ref]);
        }
    }

    private function message(Complaint $complaint, ComplaintEvent $event): NotificationMessage
    {
        return new NotificationMessage(
            kind: 'complaint_'.$event->value,
            titleKey: "complaints.notifications.{$event->value}.title",
            bodyKey: "complaints.notifications.{$event->value}.body",
            subjectType: self::SUBJECT_TYPE,
            subjectId: $complaint->id,
            urlPath: '/complaints/'.$complaint->id,
        );
    }

    /**
     * After a forward, raise, reassignment or escalation: in-app notifications about this complaint are removed from
     * everyone who can no longer open it, so an earlier handler keeps no badge or link ("earlier handlers lose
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
