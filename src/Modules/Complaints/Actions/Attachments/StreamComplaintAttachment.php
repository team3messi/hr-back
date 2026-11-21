<?php

declare(strict_types=1);

namespace Modules\Complaints\Actions\Attachments;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Storage;
use Modules\Complaints\Contracts\ComplaintVisibility;
use Modules\Complaints\Enums\ComplaintAccessAction;
use Modules\Complaints\Models\Complaint;
use Modules\Complaints\Models\ComplaintAttachment;
use Modules\Complaints\Services\ComplaintAccessLogger;
use Modules\Complaints\Services\ComplaintCrypt;
use Modules\Identity\Models\User;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Serves a signed download: re-checks, at download time, that the signed-in-the-link user still sees the complaint
 * and this attachment (404 otherwise), decrypts the file and logs the download.
 */
final readonly class StreamComplaintAttachment
{
    public function __construct(
        private ComplaintVisibility $visibility,
        private ComplaintAccessLogger $accessLog,
        private CanAccessComplaintAttachment $access,
    ) {}

    public function handle(string $attachmentId, ?string $userId): Response
    {
        $attachment = ComplaintAttachment::query()->with('complaint')->find($attachmentId);
        $user = $userId === null ? null : User::query()->find($userId);

        if (! $attachment instanceof ComplaintAttachment || ! $user instanceof User || ! $user->is_active) {
            throw new NotFoundHttpException;
        }

        $complaint = $attachment->complaint;

        if (! $complaint instanceof Complaint || ! $this->access->handle($this->visibility->viewerRole($user, $complaint), $attachment)) {
            throw new NotFoundHttpException;
        }

        $disk = Storage::disk(UploadComplaintAttachment::DISK);
        $stored = $disk->get($attachment->path);

        if ($stored === null) {
            throw new NotFoundHttpException;
        }

        try {
            $contents = app(ComplaintCrypt::class)->decryptString($stored); // H-22
        } catch (DecryptException) {
            throw new NotFoundHttpException;
        }

        $this->accessLog->record($complaint, $user, ComplaintAccessAction::AttachmentDownloaded, ['attachment_id' => $attachment->id]);

        $fallback = preg_replace('/[^A-Za-z0-9._-]+/', '_', $attachment->original_name) ?? 'attachment';

        return new Response($contents, Response::HTTP_OK, [
            'Content-Type' => $attachment->mime_type,
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $attachment->original_name, $fallback === '' ? 'attachment' : $fallback),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store, private',
        ]);
    }
}
