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
        Gate::authorize('view', $attachment);

        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return new DownloadLinkResource($store->downloadLink($attachment, $user));
    }

    /**
     * Download a request attachment (signed URL).
     *
     * Only through the signed URL from the download endpoint; no auth header. Audited.
     */
    public function file(Request $request, RequestAttachment $attachment, AttachmentStore $store): StreamedResponse
    {
        $by = $request->query('by');

        return $store->stream($attachment, is_string($by) ? $by : null);
    }
}
