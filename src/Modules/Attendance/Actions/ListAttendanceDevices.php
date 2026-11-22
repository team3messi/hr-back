<?php

declare(strict_types=1);

namespace Modules\Attendance\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Modules\Attendance\Models\AttendanceDevice;
use Modules\Identity\Models\User;

final class ListAttendanceDevices
{
    /** @return LengthAwarePaginator<int, AttendanceDevice> */
    public function handle(?bool $active, int $perPage, ?User $approvalQueueFor = null): LengthAwarePaginator
    {
        return AttendanceDevice::query()
            ->when($active !== null, fn ($query) => $query->where('is_active', $active))
            // CEO / Deputy queue: pending devices they did not set up (same rule as ApproveAttendanceDevice::mayApprove).
            ->when($approvalQueueFor !== null, fn ($query) => $query->where('approval_status', AttendanceDevice::PENDING)
                ->whereNot(fn ($by) => $by->where('registered_by_user_id', $approvalQueueFor?->id)->orWhere('allowed_ips_changed_by_user_id', $approvalQueueFor?->id)))
            ->orderBy('name')
            ->orderBy('id')
            ->paginate($perPage);
    }
}
