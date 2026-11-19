<?php

declare(strict_types=1);

namespace Modules\Complaints\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Modules\Complaints\Actions\Messages\ListComplaintMessages;
use Modules\Complaints\Actions\Messages\PostComplaintMessage;
use Modules\Complaints\Http\Requests\ComplaintMessageListRequest;
use Modules\Complaints\Http\Requests\ComplaintMessageStoreRequest;
use Modules\Complaints\Http\Resources\ComplaintMessageResource;

/**
 * @tags Complaint messages
 */
final class ComplaintMessageController
{
    /**
     * List a complaint's messages.
     *
     * The complainant sees the shared messages, the current handlers all of them; anyone else gets 404.
     * Oldest first, paginated. The handler's identity is never shown to the complainant. Every read is logged.
     */
    public function index(ComplaintMessageListRequest $request, ListComplaintMessages $action): AnonymousResourceCollection
    {
        ComplaintMessageResource::shareViewer($request->viewerRole(), $request->complaint()->submitted_by_user_id);

        return ComplaintMessageResource::collection($action->handle($request->complaint(), $request->viewer(), $request->viewerRole(), $request->perPage()));
    }

    /**
     * Post a message on a complaint.
     *
     * While the complaint is open. The complainant writes shared messages only; handlers choose `shared`
     * (the complainant sees it) or `internal` (handlers only). The other side gets a content-free notification.
     */
    public function store(ComplaintMessageStoreRequest $request, PostComplaintMessage $action): JsonResponse
    {
        ComplaintMessageResource::shareViewer($request->viewerRole(), $request->complaint()->submitted_by_user_id);

        $message = $action->handle(
            $request->complaint(),
            $request->viewer(),
            $request->viewerRole(),
            $request->audience(),
            $request->string('body')->toString(),
        );

        return (new ComplaintMessageResource($message->load('author')))->response()->setStatusCode(201);
    }
}
