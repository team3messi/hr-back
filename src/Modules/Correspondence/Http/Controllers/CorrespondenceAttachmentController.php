<?php

declare(strict_types=1);

namespace Modules\Correspondence\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Modules\Correspondence\Actions\AddCorrespondenceAttachment;
use Modules\Correspondence\Http\Requests\AttachmentRequest;
use Modules\Correspondence\Http\Resources\CorrespondenceAttachmentResource;
use Modules\Correspondence\Models\Correspondence;
use Modules\Correspondence\Models\CorrespondenceAttachment;
use Modules\Correspondence\Services\CorrespondenceAccess;
use Modules\Correspondence\Services\CorrespondenceAttachments;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;
use Modules\Shared\Services\OwnRecordGuard;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * A letter's files (CO7).
 *
 * @tags Correspondence
 */
final class CorrespondenceAttachmentController
{
    /**
     * Attach a file.
     *
     * CO7: HR and the assignees; multipart `file`, PDF / JPG / PNG checked by content, ≤ 10 MB, ≤ 10 per letter; a
     * closed letter takes none (422). Audited.
     */
    public function store(AttachmentRequest $request, Correspondence $correspondence, AddCorrespondenceAttachment $action): JsonResponse
    {
        $file = $request->file('file');
        abort_unless($file instanceof UploadedFile, 422);

        return (new CorrespondenceAttachmentResource($action->handle($request->viewer(), $correspondence, $file)))->response()->setStatusCode(201);
    }

    /**
     * Get a link to a file.
     *
     * Anyone who sees the letter (404 otherwise). A 5-minute signed URL needing no token, re-checked when opened.
     *
     * @response array{data: array{url: string, expires_at: string}}
     */
    public function link(Request $request, Correspondence $correspondence, string $attachment, CorrespondenceAccess $access, CorrespondenceAttachments $files): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        $access->ensureVisible($user, $correspondence);

        $file = CorrespondenceAttachment::query()->where('correspondence_id', $correspondence->id)->find(OwnRecordGuard::canonical($attachment));

        if (! $file instanceof CorrespondenceAttachment) {
            throw new NotFoundHttpException;
        }

        return response()->json(['data' => $files->link($file, $user)]);
    }

    /**
     * Download a file (signed link).
     *
     * The signer must still see the letter NOW (an unassigned or concerned person: 404). nosniff, no-store. Audited.
     *
     * @throws AccessDeniedHttpException invalid or expired signature
     */
    public function file(Request $request, string $attachment, CorrespondenceAccess $access, CorrespondenceAttachments $files, AuditLogger $audit): StreamedResponse
    {
        // Resolved only now, after the `signed` middleware: a bad signature answers alike for known and unknown ids.
        $file = CorrespondenceAttachment::query()->with('correspondence')->find(OwnRecordGuard::canonical($attachment)) ?? throw new NotFoundHttpException;
        $by = $request->query('by');
        $user = is_string($by) ? User::query()->find($by) : null;

        if (! $user instanceof User || ! $user->is_active || ! $access->mayView($user, $file->correspondence)) {
            throw new NotFoundHttpException;
        }

        $audit->record(AuditAction::DocumentDownloaded, $file, meta: ['correspondence_id' => $file->correspondence_id], actorUserId: $user->id);

        return $files->stream($file);
    }
}
