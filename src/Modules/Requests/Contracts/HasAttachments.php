<?php

declare(strict_types=1);

namespace Modules\Requests\Contracts;

use Illuminate\Database\Eloquent\Relations\MorphMany;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Requests\Models\RequestAttachment;

/**
 * Implemented by every Eloquent model that can carry request attachments (fault report, leave request,
 * administrative need, ...). The AttachmentStore only depends on this contract, never on the concrete
 * modules.
 */
interface HasAttachments
{
    /** The employee the request belongs to (the requester): restricted files are theirs, D5 copies go to their documents. */
    public function attachmentOwner(): Employee;

    /**
     * Whether $user may open the request's NON-restricted attachments (usually: whoever may see the request).
     * Restricted attachments (D6/E5) are decided by the AttachmentStore, never by this method.
     */
    public function attachmentsVisibleTo(User $user): bool;

    /** @return MorphMany<RequestAttachment, covariant \Illuminate\Database\Eloquent\Model> */
    public function attachments(): MorphMany;
}
