<?php

declare(strict_types=1);

namespace Modules\Complaints\Actions\Attachments;

use Illuminate\Support\Collection;
use Modules\Complaints\Enums\ComplaintAccessAction;
use Modules\Complaints\Enums\MessageAudience;
use Modules\Complaints\Enums\ViewerRole;
use Modules\Complaints\Models\Complaint;
use Modules\Complaints\Models\ComplaintAttachment;
use Modules\Complaints\Services\ComplaintAccessLogger;
use Modules\Identity\Models\User;

/** A complaint's attachments, oldest first: the complainant the shared ones, handlers all (metadata only). */
final readonly class ListComplaintAttachments
{
    public function __construct(private ComplaintAccessLogger $log) {}

    /**
     * The read is logged (PDF §5: every authorized access, Phase 9).
     *
     * @return Collection<int, ComplaintAttachment>
     */
    public function handle(Complaint $complaint, User $viewer, ViewerRole $role): Collection
    {
        $this->log->record($complaint, $viewer, ComplaintAccessAction::AttachmentsListed);

        return ComplaintAttachment::query()
            ->where('complaint_id', $complaint->id)
            ->when($role !== ViewerRole::Handler, fn ($q) => $q->where('audience', MessageAudience::Shared))
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
    }
}
