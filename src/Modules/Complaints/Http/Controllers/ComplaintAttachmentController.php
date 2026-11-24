<?php

declare(strict_types=1);

namespace Modules\Complaints\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Modules\Complaints\Actions\Attachments\CreateComplaintAttachmentLink;
use Modules\Complaints\Actions\Attachments\ListComplaintAttachments;
use Modules\Complaints\Actions\Attachments\StreamComplaintAttachment;
use Modules\Complaints\Actions\Attachments\UploadComplaintAttachment;
use Modules\Complaints\Http\Requests\ComplaintAttachmentListRequest;
use Modules\Complaints\Http\Requests\ComplaintAttachmentStoreRequest;
use Modules\Complaints\Http\Resources\ComplaintAttachmentLinkResource;
use Modules\Complaints\Http\Resources\ComplaintAttachmentResource;
use Modules\Complaints\Http\Resources\ComplaintMessageResource;
use Modules\Complaints\Models\ComplaintAttachment;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * @tags Complaint attachments
 */
final class ComplaintAttachmentController
{
    /**
     * List a complaint's attachments.
     *
     * The complainant sees the shared ones, the current handlers all of them; anyone else gets 404. Metadata only.
     */
    public function index(ComplaintAttachmentListRequest $request, ListComplaintAttachments $action): AnonymousResourceCollection
    {
        $this->share($request);

        return ComplaintAttachmentResource::collection($action->handle($request->complaint(), $request->viewer(), $request->viewerRole()));
    }

    /**
     * Attach a file to a complaint.
     *
     * While open. multipart/form-data: PDF/JPG/PNG up to 10 MB, stored encrypted. The complainant attaches shared
     * files only; handlers choose `shared` or `internal`.
     */
    public function store(ComplaintAttachmentStoreRequest $request, UploadComplaintAttachment $action): JsonResponse
    {
        $this->share($request);

        $attachment = $action->handle(
            $request->complaint(),
            $request->viewer(),
            $request->viewerRole(),
            $request->uploadedFile(),
            $request->audience(),
            $request->messageId(),
        );

        return (new ComplaintAttachmentResource($attachment))->response()->setStatusCode(201);
    }

    /**
     * Get a temporary download link.
     *
     * Same visibility as the list. A signed URL valid for 5 minutes; opening it re-checks access, decrypts the
     * file and records the download in the complaint access log.
     */
    public function link(ComplaintAttachmentListRequest $request, string $complaint, string $attachment, CreateComplaintAttachmentLink $action): ComplaintAttachmentLinkResource
    {
        $model = ComplaintAttachment::query()->find($attachment);

        if (! $model instanceof ComplaintAttachment) {
            throw new NotFoundHttpException;
        }

        return new ComplaintAttachmentLinkResource($action->handle($request->complaint(), $model, $request->viewer(), $request->viewerRole()));
    }

    /**
     * Download an attachment (signed URL).
     *
     * Only reachable through the URL returned by the download-link endpoint.
     *
     * @unauthenticated
     *
     * @throws AccessDeniedHttpException invalid or expired signature
     */
    public function file(Request $request, string $attachment, StreamComplaintAttachment $action): Response
    {
        $by = $request->query('by');

        return $action->handle($attachment, is_string($by) ? $by : null);
    }

    private function share(ComplaintAttachmentListRequest|ComplaintAttachmentStoreRequest $request): void
    {
        ComplaintMessageResource::shareViewer($request->viewerRole(), $request->complaint()->submitted_by_user_id);
    }
}
