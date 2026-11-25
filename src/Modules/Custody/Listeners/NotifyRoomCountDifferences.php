<?php

declare(strict_types=1);

namespace Modules\Custody\Listeners;

use Modules\Custody\Events\RoomCountDifferencesFound;
use Modules\Custody\Models\InventoryCount;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Notifications\NotificationMessage;
use Modules\Notifications\Notifier;
use Modules\Shared\Services\OwnRecordGuard;

/**
 * R6 / V38: a completed count (room or department) with differences goes to HR (inventory.manage), never to the person
 * who counted or signed it. The room or department name only; the differences themselves are on the count.
 */
final readonly class NotifyRoomCountDifferences
{
    public function __construct(private Notifier $notifier) {}

    public function handle(RoomCountDifferencesFound $event): void
    {
        $count = InventoryCount::query()->with(['room', 'department'])->find($event->inventoryCountId);

        if (! $count instanceof InventoryCount) {
            return;
        }

        $recipients = User::permission(Permission::InventoryManage->value)->where('is_active', true)->get()
            ->reject(fn (User $u): bool => OwnRecordGuard::same($u->employee_id, $count->signed_by_employee_id)
                || OwnRecordGuard::same($u->employee_id, $count->counted_by_employee_id));

        $room = $count->room;
        $key = $room !== null ? 'room_count_differences' : 'count_differences';
        $place = $room !== null
            ? ['room' => ['ar' => $room->name_ar, 'en' => $room->name_en ?: $room->name_ar]]
            : ['department' => ['ar' => $count->department->name_ar, 'en' => $count->department->name_en ?: $count->department->name_ar]];

        $this->notifier->send($recipients, new NotificationMessage(
            kind: 'custody.'.$key,
            titleKey: "custody.room_counts.notifications.{$key}.title",
            bodyKey: "custody.room_counts.notifications.{$key}.body",
            localizedParams: $place,
            subjectType: 'inventory_count',
            subjectId: $count->id,
            urlPath: "/custody/counts/{$count->id}",
        ));
    }
}
