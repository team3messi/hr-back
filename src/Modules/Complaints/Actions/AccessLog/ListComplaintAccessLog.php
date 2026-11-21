<?php

declare(strict_types=1);

namespace Modules\Complaints\Actions\AccessLog;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Modules\Complaints\Enums\ComplaintAccessAction;
use Modules\Complaints\Models\Complaint;
use Modules\Complaints\Models\ComplaintAccessLog;
use Modules\Complaints\Services\ComplaintAccessLogger;
use Modules\Identity\Models\User;

/**
 * One complaint's access-log entries (metadata only: who, when, what, never content), newest first, for its current
 * handlers or the Deputy CEO. The read itself is logged first.
 */
final readonly class ListComplaintAccessLog
{
    public function __construct(private ComplaintAccessLogger $accessLog) {}

    /** @return LengthAwarePaginator<int, ComplaintAccessLog> */
    public function handle(Complaint $complaint, User $viewer, int $perPage): LengthAwarePaginator
    {
        $this->accessLog->record($complaint, $viewer, ComplaintAccessAction::AccessLogViewed);

        return ComplaintAccessLog::query()
            ->with('user')
            ->where('complaint_id', $complaint->id)
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->paginate($perPage);
    }
}
