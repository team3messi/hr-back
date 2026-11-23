<?php

declare(strict_types=1);

namespace Modules\Attendance\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Modules\Attendance\Models\AttendancePunch;
use Modules\Identity\Models\User;

/**
 * Security audit G-04: device punches waiting in quarantine (outside the accepted window), oldest first, for HR to
 * release or void. A reviewer never sees (and so never handles) their OWN punches here (H-04).
 */
final class ListQuarantinedPunches
{
    /** @return LengthAwarePaginator<int, AttendancePunch> */
    public function handle(User $viewer, ?string $deviceId, int $perPage): LengthAwarePaginator
    {
        return AttendancePunch::query()
            ->inQuarantine()
            ->with(['employee' => fn ($q) => $q->withTrashed(), 'device'])
            ->when($viewer->employee_id !== null, fn ($q) => $q->where(fn ($own) => $own->whereNull('employee_id')->orWhere('employee_id', '!=', $viewer->employee_id)))
            ->when($deviceId !== null, fn ($q) => $q->where('device_id', $deviceId))
            ->orderBy('quarantined_at')
            ->orderBy('id')
            ->paginate($perPage);
    }

    /**
     * H-16: the device's offline period behind its waiting batch: from = its last contact before the reconnection, to =
     * the push that delivered the buffer.
     *
     * @return array{from: string|null, to: string}|null
     */
    public function offlinePeriod(string $deviceId): ?array
    {
        $row = AttendancePunch::query()->inQuarantine()->where('device_id', $deviceId)
            ->toBase()
            ->selectRaw('min(quarantine_device_offline_since) as offline_from, max(created_at) as delivered_at')
            ->first();

        if ($row === null || ! is_string($row->delivered_at)) {
            return null;
        }

        return [
            'from' => is_string($row->offline_from) ? CarbonImmutable::parse($row->offline_from)->toIso8601String() : null,
            'to' => CarbonImmutable::parse($row->delivered_at)->toIso8601String(),
        ];
    }
}
