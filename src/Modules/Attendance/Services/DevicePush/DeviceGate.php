<?php

declare(strict_types=1);

namespace Modules\Attendance\Services\DevicePush;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Modules\Attendance\Models\AttendanceDevice;

/**
 * Authenticates an ADMS request (T8): the SN query parameter must be the serial number of an ACTIVE registered
 * device that has an IP allow-list (owner decision: required), and the request must come from one of those IPs /
 * ranges. $request->ip() only honours X-Forwarded-For from trusted proxies (deployment: trust only the load
 * balancer). Every rejection: the same plain-text 403 "ERROR" for the caller, the reason in a warning log.
 * Accepted requests update last_seen_at.
 */
final class DeviceGate
{
    public function authenticate(Request $request): AttendanceDevice
    {
        $serial = $request->query('SN');
        $ip = (string) $request->ip();
        $serial = is_string($serial) ? trim($serial) : '';

        if ($serial === '') {
            $this->reject('missing serial number', null, $ip, $request);
        }

        $device = AttendanceDevice::query()->where('serial_number', $serial)->first();

        if ($device === null) {
            $this->reject('unknown serial number', $serial, $ip, $request);
        }

        if (! $device->is_active) {
            $this->reject('inactive device', $serial, $ip, $request);
        }

        $allowed = $device->allowed_ips ?? [];

        if ($allowed === []) {
            $this->reject('the device has no IP allow-list: set allowed_ips (the office public IP) in PATCH /api/v1/attendance/devices/'.$device->id, $serial, $ip, $request);
        }

        if (! IpAllowList::allows($ip, $allowed)) {
            $this->reject('address not in the allow-list', $serial, $ip, $request);
        }

        // Quiet update: last_seen_at is excluded from the audit log and changes on every request.
        AttendanceDevice::query()->whereKey($device->id)->update(['last_seen_at' => now()]);

        return $device;
    }

    private function reject(string $reason, ?string $serial, string $ip, Request $request): never
    {
        $table = $request->query('table');

        Log::warning('Attendance device push rejected: '.$reason, [
            'serial_number' => DevicePushLog::clean($serial),
            'ip' => DevicePushLog::clean($ip),
            'path' => DevicePushLog::clean($request->path()),
            'table' => DevicePushLog::clean(is_string($table) ? $table : null),
        ]);

        throw new DevicePushRejected($reason);
    }
}
