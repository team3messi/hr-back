<?php

declare(strict_types=1);

namespace Modules\Complaints\Actions\AccessLog;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Modules\Complaints\Models\ComplaintAccessLog;

/** The owner's oversight: access-log entries of every complaint (metadata only), newest first, optionally filtered. */
final class ListComplaintAccessLogOversight
{
    /** @return LengthAwarePaginator<int, ComplaintAccessLog> */
    public function handle(?string $complaintId, ?string $userId, int $perPage): LengthAwarePaginator
    {
        return ComplaintAccessLog::query()
            ->with('user')
            ->when($complaintId !== null, fn ($q) => $q->where('complaint_id', $complaintId))
            ->when($userId !== null, fn ($q) => $q->where('user_id', $userId))
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->paginate($perPage);
    }
}
