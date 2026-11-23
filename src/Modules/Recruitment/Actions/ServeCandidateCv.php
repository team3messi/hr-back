<?php

declare(strict_types=1);

namespace Modules\Recruitment\Actions;

use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Modules\Identity\Models\User;
use Modules\Recruitment\Models\Candidate;
use Modules\Recruitment\Services\CandidateAccess;
use Modules\Recruitment\Services\CandidateAudit;
use Modules\Shared\Enums\AuditAction;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * R4: the CV through its signed link, re-checked at open: the requester is still active and still sees the candidate
 * (HR, or the head of its exact department NOW), else 403. Attachment, nosniff, no-store; audited.
 */
final readonly class ServeCandidateCv
{
    public function __construct(private CandidateAccess $access, private CandidateAudit $audit) {}

    public function handle(Candidate $candidate, ?string $byUserId): Response
    {
        $user = $byUserId === null ? null : User::query()->find($byUserId);

        if (! $user instanceof User || ! $user->is_active || ! $this->access->mayView($user, $candidate)) {
            throw new AccessDeniedHttpException;
        }

        $disk = Storage::disk(UploadCandidateCv::DISK);

        $path = $candidate->cv_path;

        if ($path === null || ! $disk->exists($path)) {
            throw new NotFoundHttpException;
        }

        $this->audit->event(AuditAction::DocumentDownloaded, $candidate, ['file' => 'cv'], $user->id);

        $content = $disk->get($path);

        if ($content === null) {
            throw new NotFoundHttpException;
        }

        // A CV is at most 10 MB: the body is sent whole.
        return new Response($content, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, 'cv.pdf'),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store, private',
        ]);
    }
}
