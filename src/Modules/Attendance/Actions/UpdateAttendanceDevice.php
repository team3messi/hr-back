<?php

declare(strict_types=1);

namespace Modules\Attendance\Actions;

use Modules\Attendance\Models\AttendanceDevice;
use Modules\Attendance\Services\DevicePush\DeviceChangeNotice;
use Modules\Identity\Models\User;

/** Renames, moves, changes the IP allow-list or (de)activates a device (audited). The serial number never changes. */
final readonly class UpdateAttendanceDevice
{
    public function __construct(private DeviceChangeNotice $notice) {}

    /** @param  array{name?: string, location?: string|null, allowed_ips?: list<string>, is_active?: bool}  $data */
    public function handle(AttendanceDevice $device, array $data, ?User $actor = null): AttendanceDevice
    {
        $device->fill($data);

        // G-45: whoever last changed the allow-list: their own punches through this device are quarantined.
        $ipsChanged = $device->isDirty('allowed_ips');

        if ($ipsChanged) {
            $device->allowed_ips_changed_by_user_id = $actor?->id;
            // G-46: any allow-list change needs a second person's approval again.
            $device->approval_status = AttendanceDevice::PENDING;
            $device->approved_by_user_id = null;
            $device->approved_at = null;
        }

        $device->save();

        if ($ipsChanged) {
            $this->notice->send($device, 'ips_changed', $actor);
        }

        return $device;
    }
}
