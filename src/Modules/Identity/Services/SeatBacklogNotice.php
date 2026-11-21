<?php

declare(strict_types=1);

namespace Modules\Identity\Services;

use Illuminate\Support\Facades\DB;
use Modules\Identity\Events\ProtectedRolesChanged;
use Modules\Identity\Models\User;
use Modules\Notifications\NotificationMessage;
use Modules\Notifications\Notifier;

/**
 * V20: when an executive seat (ceo / deputy_ceo) is filled, each module tells the new holder ONCE how many decisions
 * wait for them (content-free: a count only). Idempotent per seat assignment: the notice carries the seat's
 * assignment as its subject and is skipped when the holder already has it.
 */
final readonly class SeatBacklogNotice
{
    public function __construct(private Notifier $notifier) {}

    /**
     * The active new holder of a seat filled by $event, with the seat name; null when no seat was filled.
     *
     * @return array{holder: User, seat: string}|null
     */
    public function filledSeat(ProtectedRolesChanged $event): ?array
    {
        $seats = array_values(array_intersect($event->added, RoleGrantGuard::SEATS));

        if ($seats === []) {
            return null;
        }

        $holder = User::query()->whereKey($event->userId)->where('is_active', true)->first();

        return $holder instanceof User ? ['holder' => $holder, 'seat' => $seats[0]] : null;
    }

    public function send(User $holder, string $seat, string $kind, int $count, string $keyPrefix, string $urlPath): void
    {
        if ($count === 0) {
            return;
        }

        $assignedAt = DB::table('executive_seats')->where('seat', $seat)->where('user_uuid', $holder->id)->value('assigned_at');

        if ($assignedAt === null) {
            return;
        }

        $subject = "{$seat}:{$holder->id}:{$assignedAt}";

        $already = DB::table('notifications')->where('notifiable_id', $holder->id)->where('type', $kind)
            ->where('data->subject_id', $subject)->exists();

        if ($already) {
            return;
        }

        $this->notifier->send([$holder], new NotificationMessage(
            kind: $kind,
            titleKey: "{$keyPrefix}.title",
            bodyKey: "{$keyPrefix}.body",
            params: ['count' => $count],
            subjectType: 'executive_seat',
            subjectId: $subject,
            urlPath: $urlPath,
        ));
    }
}
