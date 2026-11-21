<?php

declare(strict_types=1);

namespace Modules\Attendance\Services\DevicePush;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Modules\Attendance\Models\AttendanceDevice;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Notifications\NotificationMessage;
use Modules\Notifications\Notifier;

/** G-46: the CEO and the Deputy CEO hear of every device registration and allowed-IP change (sent after commit). */
final readonly class DeviceChangeNotice
{
    public function __construct(private Notifier $notifier) {}

    /** @param  'registered'|'ips_changed'  $kind */
    public function send(AttendanceDevice $device, string $kind, ?User $actor): void
    {
        DB::afterCommit(function () use ($device, $kind, $actor): void {
            $recipients = User::query()
                ->where('is_active', true)
                ->whereHas('roles', fn (Builder $q) => $q->whereIn('name', [Role::Ceo->value, Role::DeputyCeo->value]))
                ->get();

            $this->notifier->send($recipients, new NotificationMessage(
                kind: "attendance.device_{$kind}",
                titleKey: "attendance_devices.notifications.{$kind}.title",
                bodyKey: "attendance_devices.notifications.{$kind}.body",
                params: ['device' => $device->name, 'serial' => $device->serial_number, 'actor' => $actor === null ? '-' : $actor->name],
                subjectType: 'attendance_device',
                subjectId: $device->id,
                urlPath: "/attendance/devices/{$device->id}",
            ));
        });
    }
}
