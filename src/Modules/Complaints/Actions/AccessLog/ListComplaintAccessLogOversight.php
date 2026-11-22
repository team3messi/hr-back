<?php

declare(strict_types=1);

namespace Modules\Complaints\Actions\AccessLog;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Modules\Complaints\Contracts\ComplaintVisibility;
use Modules\Complaints\Models\ComplaintAccessLog;
use Modules\Complaints\Services\ComplaintReference;
use Modules\Identity\Models\User;

/**
 * The Deputy CEO's oversight (V15): access-log entries of every complaint (metadata only), newest first, optionally
 * filtered by complaint reference only (no per-user filter or totals: owner decision #2); never of a complaint where the
 * reader is an accused party.
 */
final readonly class ListComplaintAccessLogOversight
{
    public function __construct(
        private ComplaintVisibility $visibility,
        private ComplaintReference $references,
    ) {}

    /** @return LengthAwarePaginator<int, ComplaintAccessLog> */
    public function handle(User $reader, ?string $complaintRef, int $perPage): LengthAwarePaginator
    {
        // An unknown reference filters to nothing, exactly like a real one with no entries the reader may see.
        $complaintId = $complaintRef === null ? null : ($this->references->resolve($complaintRef) ?? '');

        return ComplaintAccessLog::query()
            ->with('user')
            // Delegation entries (G-19) belong to no complaint: kept (NOT IN would drop their NULL complaint_id).
            ->where(fn ($q) => $q->whereNull('complaint_id')->orWhereNotIn('complaint_id', $this->visibility->partyComplaintIds($reader)))
            ->when($complaintId !== null, fn ($q) => $complaintId === '' ? $q->whereRaw('false') : $q->where('complaint_id', $complaintId))
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->paginate($perPage);
    }
}
