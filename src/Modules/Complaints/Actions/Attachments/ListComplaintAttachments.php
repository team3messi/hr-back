<?php

declare(strict_types=1);

namespace Modules\Complaints\Actions\Attachments;

use Illuminate\Support\Collection;
use Modules\Complaints\Enums\MessageAudience;
use Modules\Complaints\Enums\ViewerRole;
use Modules\Complaints\Models\Complaint;
use Modules\Complaints\Models\ComplaintAttachment;

/** A complaint's attachments, oldest first: the complainant the shared ones, handlers all (metadata only). */
final class ListComplaintAttachments
{
    /** @return Collection<int, ComplaintAttachment> */
    public function handle(Complaint $complaint, ViewerRole $role): Collection
    {
        return ComplaintAttachment::query()
            ->where('complaint_id', $complaint->id)
            ->when($role !== ViewerRole::Handler, fn ($q) => $q->where('audience', MessageAudience::Shared))
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
    }
}
