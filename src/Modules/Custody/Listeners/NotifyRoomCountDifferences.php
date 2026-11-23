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

/** R6: the room count's differences go to HR (inventory.manage), never to the person who signed it. Room name only. */
final readonly class NotifyRoomCountDifferences
{
    public function __construct(private Notifier $notifier) {}

    public function handle(RoomCountDifferencesFound $event): void
    {
        $count = InventoryCount::query()->with('room')->find($event->inventoryCountId);

        if (! $count instanceof InventoryCount || $count->room === null) {
            return;
        }

        $recipients = User::permission(Permission::InventoryManage->value)->where('is_active', true)->get()
            ->reject(fn (User $u): bool => OwnRecordGuard::same($u->employee_id, $count->signed_by_employee_id));

        $this->notifier->send($recipients, new NotificationMessage(
            kind: 'custody.room_count_differences',
            titleKey: 'custody.room_counts.notifications.room_count_differences.title',
            bodyKey: 'custody.room_counts.notifications.room_count_differences.body',
            params: ['room' => $count->room->name_ar],
            subjectType: 'inventory_count',
            subjectId: $count->id,
            urlPath: "/custody/counts/{$count->id}",
        ));
    }
}
