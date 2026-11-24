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
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * @tags Requests: attachments
 */
final class AttachmentController
{
    /**
     * Constructor-injected on purpose: Scramble reads any ACTION parameter whose class has a `rules()` method as a Form
     * Request, and AttachmentStore::rules() (upload rules) would become bogus query parameters in the OpenAPI document.
     */
    public function __construct(private AttachmentStore $store) {}

    /**
     * Get a download link for a request attachment.
     *
     * Whoever may see the request; restricted files (e.g. medical reports) only by the requester, HR and
     * Administration, never by department managers. Returns a 5-minute signed URL.
     */
    public function downloadLink(Request $request, RequestAttachment $attachment): DownloadLinkResource
    {
        // Unknown and forbidden answer the same.
        abort_unless(Gate::allows('view', $attachment), 404);

        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return new DownloadLinkResource($this->store->downloadLink($attachment, $user));
    }

    /**
     * Download a request attachment (signed URL).
     *
     * Only through the signed URL from the download endpoint; no auth header. Audited.
     *
     * @throws AccessDeniedHttpException
     */
    public function file(Request $request, string $attachment): StreamedResponse
    {
        // Resolved only now, after the `signed` middleware: a bad signature answers alike for known and unknown ids.
        $attachment = RequestAttachment::query()->find($attachment) ?? throw new NotFoundHttpException;
        $by = $request->query('by');
        $by = is_string($by) ? $by : null;
        abort_unless($this->signerMay($by, 'view', $attachment), 404);

        return $this->store->stream($attachment, $by);
    }

    /** The signer must still be an active account allowed to see the file NOW; otherwise 404 (as unknown). */
    private function signerMay(?string $userId, string $ability, object $subject): bool
    {
        $user = $userId === null ? null : User::query()->find($userId);

        return $user instanceof User && $user->is_active && Gate::forUser($user)->allows($ability, $subject);
    }
}
