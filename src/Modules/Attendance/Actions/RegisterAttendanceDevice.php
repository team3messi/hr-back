<?php

declare(strict_types=1);

namespace Modules\Attendance\Actions;

use Modules\Attendance\Models\AttendanceDevice;

/** Registers a device by serial number (T8, audited); it is active unless is_active=false. */
final class RegisterAttendanceDevice
{
    /** @param  array{name?: string, location?: string|null, allowed_ips?: list<string>, is_active?: bool}  $data */
    public function handle(string $serialNumber, array $data): AttendanceDevice
    {
        return AttendanceDevice::query()->create(['serial_number' => $serialNumber, 'is_active' => true, ...$data]);
    }
}
