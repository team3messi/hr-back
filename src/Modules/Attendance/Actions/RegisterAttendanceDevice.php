<?php

declare(strict_types=1);

namespace Modules\Attendance\Actions;

use Modules\Attendance\Models\AttendanceDevice;
use Modules\Attendance\Services\DevicePush\DeviceChangeNotice;
use Modules\Identity\Models\User;

/** Registers a device by serial number (T8, audited); it is active unless is_active=false. */
final readonly class RegisterAttendanceDevice
{
    public function __construct(private DeviceChangeNotice $notice) {}

    /** @param  array{name?: string, location?: string|null, allowed_ips?: list<string>, is_active?: bool}  $data */
    public function handle(string $serialNumber, array $data, ?User $actor = null): AttendanceDevice
    {
        // G-45: who registered it (and so set its allow-list): their own punches through it are quarantined.
        $device = AttendanceDevice::query()->create([
            'serial_number' => $serialNumber, 'is_active' => true, ...$data,
            'registered_by_user_id' => $actor?->id,
            'allowed_ips_changed_by_user_id' => $actor?->id,
            // G-46: a new device waits for a SECOND person; until then every punch from it is quarantined.
            'approval_status' => AttendanceDevice::PENDING,
        ]);

        $this->notice->send($device, 'registered', $actor);

        return $device;
    }
}
