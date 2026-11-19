<?php

declare(strict_types=1);

namespace Modules\Attendance\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Modules\Attendance\Models\AttendanceDevice;

final class ListAttendanceDevices
{
    /** @return LengthAwarePaginator<int, AttendanceDevice> */
    public function handle(?bool $active, int $perPage): LengthAwarePaginator
    {
        return AttendanceDevice::query()
            ->when($active !== null, fn ($query) => $query->where('is_active', $active))
            ->orderBy('name')
            ->orderBy('id')
            ->paginate($perPage);
    }
}
