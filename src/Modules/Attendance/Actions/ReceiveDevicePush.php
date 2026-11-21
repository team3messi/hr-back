<?php

declare(strict_types=1);

namespace Modules\Attendance\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Modules\Attendance\Enums\PunchSource;
use Modules\Attendance\Models\AttendanceDevice;
use Modules\Attendance\Services\DevicePush\AdmsProtocol;
use Modules\Attendance\Services\DevicePush\DevicePushLog;
use Modules\Attendance\Services\PunchRecorder;

/**
 * Stores an ADMS upload (POST /iclock/cdata). ATTLOG records go through PunchRecorder (matching by fingerprint
 * ID, unknown IDs kept as unmatched, exact duplicates ignored: a device that resends after a lost reply causes
 * no double punch). Other tables (OPERLOG, ATTPHOTO, USERINFO, …) are acknowledged and ignored.
 *
 * Returns the reply text: "OK: <records accepted>" (stored + already known), which tells the device it can
 * drop them. Malformed or implausible lines are logged and skipped, never failing the batch. At most
 * AdmsProtocol::MAX_LINES_PER_PUSH lines are handled per push; the device resends the rest.
 */
final readonly class ReceiveDevicePush
{
    public function __construct(
        private AdmsProtocol $protocol,
        private PunchRecorder $recorder,
    ) {}

    public function handle(AttendanceDevice $device, ?string $table, string $body): string
    {
        if (strtoupper((string) $table) !== 'ATTLOG') {
            return 'OK';
        }

        $parsed = $this->protocol->parseAttendanceLog($body);

        if ($parsed['invalid'] !== []) {
            Log::warning('Attendance device sent malformed ATTLOG lines', [
                'serial_number' => DevicePushLog::clean($device->serial_number),
                'lines' => array_map(DevicePushLog::clean(...), array_slice($parsed['invalid'], 0, 20)),
                'count' => count($parsed['invalid']),
            ]);
        }

        if ($parsed['truncated'] > 0) {
            Log::info('Attendance device push above the per-push limit: the rest will be resent', [
                'serial_number' => DevicePushLog::clean($device->serial_number),
                'limit' => AdmsProtocol::MAX_LINES_PER_PUSH,
                'left_for_resend' => $parsed['truncated'],
            ]);
        }

        // The device row was read before DeviceGate's quiet last_seen_at update: this is when it was last seen BEFORE this push.
        $offlineSince = $device->last_seen_at === null ? null : CarbonImmutable::instance($device->last_seen_at);
        $counts = $this->recorder->recordFromMachine($parsed['punches'], PunchSource::Device, deviceId: $device->id, deviceOfflineSince: $offlineSince);

        return 'OK: '.($counts['inserted'] + $counts['duplicate']);
    }
}
