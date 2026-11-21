<?php

declare(strict_types=1);

namespace Modules\Requests\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\Documents\Http\Resources\DownloadLinkResource;
use Modules\Identity\Models\User;
use Modules\Requests\Models\RequestAttachment;
use Modules\Requests\Services\AttachmentStore;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * @tags Requests: attachments
 */
final class AttachmentController
{
    /**
     * Get a download link for a request attachment.
     *
     * Whoever may see the request; restricted files (e.g. medical reports) only by the requester, HR and
     * Administration, never by department managers. Returns a 5-minute signed URL.
     */
    public function downloadLink(Request $request, RequestAttachment $attachment, AttachmentStore $store): DownloadLinkResource
    {
        // Unknown and forbidden answer the same (Phase 9).
        abort_unless(Gate::allows('view', $attachment), 404);

        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return new DownloadLinkResource($store->downloadLink($attachment, $user));
    }

    /**
     * Download a request attachment (signed URL).
     *
     * Only through the signed URL from the download endpoint; no auth header. Audited.
     */
    public function file(Request $request, string $attachment, AttachmentStore $store): StreamedResponse
    {
        // Resolved only now, after the `signed` middleware: a bad signature answers alike for known and unknown ids.
        $attachment = RequestAttachment::query()->find($attachment) ?? throw new NotFoundHttpException;
        $by = $request->query('by');
        $by = is_string($by) ? $by : null;
        abort_unless($this->signerMay($by, 'view', $attachment), 404);

        return $store->stream($attachment, $by);
    }

    /** Phase 9: the signer must still be an active account allowed to see the file NOW; otherwise 404 (as unknown). */
    private function signerMay(?string $userId, string $ability, object $subject): bool
    {
        $user = $userId === null ? null : User::query()->find($userId);

        return $user instanceof User && $user->is_active && Gate::forUser($user)->allows($ability, $subject);
    }
}
