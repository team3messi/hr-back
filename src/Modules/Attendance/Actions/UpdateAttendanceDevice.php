<?php

declare(strict_types=1);

namespace Modules\Attendance\Actions;

use Modules\Attendance\Models\AttendanceDevice;

/** Renames, moves, changes the IP allow-list or (de)activates a device (audited). The serial number never changes. */
final class UpdateAttendanceDevice
{
    /** @param  array{name?: string, location?: string|null, allowed_ips?: list<string>, is_active?: bool}  $data */
    public function handle(AttendanceDevice $device, array $data): AttendanceDevice
    {
        $device->fill($data)->save();

        return $device;
    }
}
