<?php

declare(strict_types=1);

namespace Modules\Requests\Policies;

use Modules\Identity\Models\User;
use Modules\Requests\Models\RequestAttachment;
use Modules\Requests\Services\AttachmentStore;

/** Opening a request attachment: the AttachmentStore rules (restricted files never reach managers, D6/E5). */
final readonly class RequestAttachmentPolicy
{
    public function __construct(private AttachmentStore $attachments) {}

    public function view(User $user, RequestAttachment $attachment): bool
    {
        return $this->attachments->canView($user, $attachment);
    }
}
