<?php

declare(strict_types=1);

namespace Modules\Complaints\Actions\Attachments;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;
use Modules\Complaints\Enums\ViewerRole;
use Modules\Complaints\Models\Complaint;
use Modules\Complaints\Models\ComplaintAttachment;
use Modules\Identity\Models\User;
use Modules\Shared\Http\Middleware\EnsureSignedRequesterUsable;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * A 5-minute signed URL to download an attachment. The requester is part of the signed parameters: the download
 * re-checks THEIR access at that moment (a raise or a handler change in between closes the door) and is logged.
 */
final readonly class CreateComplaintAttachmentLink
{
    public const int URL_MINUTES = EnsureSignedRequesterUsable::LINK_MINUTES;

    public function __construct(private CanAccessComplaintAttachment $access) {}

    /** @return array{url: string, expires_at: string} */
    public function handle(Complaint $complaint, ComplaintAttachment $attachment, User $requester, ViewerRole $role): array
    {
        if ($attachment->complaint_id !== $complaint->id || ! $this->access->handle($role, $attachment)) {
            throw new NotFoundHttpException;
        }

        $expiresAt = Carbon::now()->addMinutes(self::URL_MINUTES);

        return [
            'url' => URL::temporarySignedRoute('complaints.attachments.file', $expiresAt, ['attachment' => $attachment->id, 'by' => $requester->id, EnsureSignedRequesterUsable::STAMP_PARAMETER => EnsureSignedRequesterUsable::passwordStamp($requester)]),
            'expires_at' => $expiresAt->toIso8601String(),
        ];
    }
}
