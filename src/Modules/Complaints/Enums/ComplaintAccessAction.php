<?php

declare(strict_types=1);

namespace Modules\Complaints\Enums;

/** Every authorized read or action written to complaint_access_logs (§13.2-7). */
enum ComplaintAccessAction: string
{
    case Viewed = 'viewed';
    case Filed = 'filed';
    case AttachmentUploaded = 'attachment_uploaded';
    case AttachmentDownloaded = 'attachment_downloaded';
    case MessagePosted = 'message_posted';
    case LevelRaised = 'level_raised';
    case Forwarded = 'forwarded';
    case Taken = 'taken';
    case Assigned = 'assigned';
    case Escalated = 'escalated';
    case Closed = 'closed';
    case Disclosed = 'disclosed';
    case AccessLogViewed = 'access_log_viewed';
    /** The complaint appeared in a list I read (Phase 9). */
    case Listed = 'listed';
    /** I read its attachment list (Phase 9). */
    case AttachmentsListed = 'attachments_listed';
    /** The system moved it to HR because its frozen department manager no longer handles it (G-07 / G-40). */
    case Rerouted = 'rerouted';

    /** G-19: the CEO granted a complaint delegation (no complaint: complaint_id is null; meta names the delegation). */
    case DelegationGranted = 'delegation_granted';

    /** G-19: the CEO revoked a complaint delegation (no complaint). */
    case DelegationRevoked = 'delegation_revoked';

    /** A read (vs a write). The Deputy CEO's oversight shows only `viewed` / `updated`, so no action hints at the level (V15). */
    public function isRead(): bool
    {
        return in_array($this, [self::Viewed, self::Listed, self::AttachmentDownloaded, self::AttachmentsListed, self::AccessLogViewed], true);
    }

    /** The generic category shown to oversight readers. */
    public function oversightCategory(): string
    {
        if ($this->isDelegation()) {
            return $this->value; // about no complaint: it reveals no level or channel
        }

        return $this->isRead() ? 'viewed' : 'updated';
    }

    public function isDelegation(): bool
    {
        return $this === self::DelegationGranted || $this === self::DelegationRevoked;
    }
}
