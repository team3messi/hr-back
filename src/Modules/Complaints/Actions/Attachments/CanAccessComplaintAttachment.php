<?php

declare(strict_types=1);

namespace Modules\Complaints\Actions\Attachments;

use Modules\Complaints\Enums\MessageAudience;
use Modules\Complaints\Enums\ViewerRole;
use Modules\Complaints\Models\ComplaintAttachment;

/** Which attachments a viewer role may see: handlers all, the complainant the shared ones, nobody else any. */
final class CanAccessComplaintAttachment
{
    public function handle(ViewerRole $role, ComplaintAttachment $attachment): bool
    {
        return match ($role) {
            ViewerRole::Handler => true,
            ViewerRole::Complainant => $attachment->audience === MessageAudience::Shared,
            default => false,
        };
    }
}
