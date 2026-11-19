<?php

declare(strict_types=1);

namespace Modules\Complaints\Actions\Messages;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Modules\Complaints\Enums\ComplaintAccessAction;
use Modules\Complaints\Enums\MessageAudience;
use Modules\Complaints\Enums\ViewerRole;
use Modules\Complaints\Models\Complaint;
use Modules\Complaints\Models\ComplaintMessage;
use Modules\Complaints\Services\ComplaintAccessLogger;
use Modules\Identity\Models\User;

/** A complaint's messages, oldest first: the complainant sees the shared ones, handlers all. The read is logged. */
final readonly class ListComplaintMessages
{
    public function __construct(private ComplaintAccessLogger $accessLog) {}

    /** @return LengthAwarePaginator<int, ComplaintMessage> */
    public function handle(Complaint $complaint, User $viewer, ViewerRole $role, int $perPage): LengthAwarePaginator
    {
        $this->accessLog->record($complaint, $viewer, ComplaintAccessAction::Viewed, ['surface' => 'messages']);

        return ComplaintMessage::query()
            ->with('author')
            ->where('complaint_id', $complaint->id)
            ->when($role !== ViewerRole::Handler, fn ($q) => $q->where('audience', MessageAudience::Shared))
            ->orderBy('created_at')
            ->orderBy('id')
            ->paginate($perPage);
    }
}
