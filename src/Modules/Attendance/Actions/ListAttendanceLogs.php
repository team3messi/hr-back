<?php

declare(strict_types=1);

namespace Modules\Attendance\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Pagination\LengthAwarePaginator;
use Modules\Attendance\Models\AttendancePunch;

/**
 * Raw stored punches (all sources, voided ones flagged, quarantined ones included), newest first. Read-only.
 * `from` / `to` are Asia/Baghdad calendar days.
 */
final class ListAttendanceLogs
{
    /** @return LengthAwarePaginator<int, AttendancePunch> */
    public function handle(?string $employeeId, ?string $from, ?string $to, int $perPage): LengthAwarePaginator
    {
        $timezone = config()->string('app.timezone');

        return AttendancePunch::query()
            ->when($employeeId !== null, fn ($q) => $q->where('employee_id', $employeeId))
            ->when($from !== null, fn ($q) => $q->where('punched_at', '>=', CarbonImmutable::createFromFormat('!Y-m-d', (string) $from, $timezone)))
            ->when($to !== null, fn ($q) => $q->where('punched_at', '<', CarbonImmutable::createFromFormat('!Y-m-d', (string) $to, $timezone)?->addDay()))
            ->orderByDesc('punched_at')
            ->orderByDesc('id')
            ->paginate($perPage);
    }
}
