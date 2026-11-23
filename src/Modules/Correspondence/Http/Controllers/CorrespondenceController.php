<?php

declare(strict_types=1);

namespace Modules\Correspondence\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Modules\Correspondence\Actions\AddCorrespondenceComment;
use Modules\Correspondence\Actions\AssignCorrespondence;
use Modules\Correspondence\Actions\ChangeCorrespondenceStatus;
use Modules\Correspondence\Actions\ListCorrespondence;
use Modules\Correspondence\Actions\RegisterCorrespondence;
use Modules\Correspondence\Actions\UnassignCorrespondence;
use Modules\Correspondence\Actions\UpdateCorrespondence;
use Modules\Correspondence\Http\Requests\AssigneesRequest;
use Modules\Correspondence\Http\Requests\ChangeStatusRequest;
use Modules\Correspondence\Http\Requests\CommentRequest;
use Modules\Correspondence\Http\Requests\ListCorrespondenceRequest;
use Modules\Correspondence\Http\Requests\StoreCorrespondenceRequest;
use Modules\Correspondence\Http\Requests\UpdateCorrespondenceRequest;
use Modules\Correspondence\Http\Resources\CorrespondenceCommentResource;
use Modules\Correspondence\Http\Resources\CorrespondenceResource;
use Modules\Correspondence\Models\Correspondence;
use Modules\Correspondence\Services\CorrespondenceAccess;
use Modules\Identity\Models\User;

/**
 * Incoming and outgoing correspondence (الصادر والوارد, PHASE_11_PLAN §0.5 CO1–CO7, §8). Never deleted.
 *
 * @tags Correspondence
 */
final class CorrespondenceController
{
    /** The relations of the detail view. */
    public const array DETAIL = ['createdBy.employee', 'activeAssignees.user.employee', 'inReplyTo', 'replies', 'concerns.employee', 'comments.author.employee', 'attachments'];

    /**
     * The correspondence register.
     *
     * CO2 / C4: only the letters you may see: HR, the CEO and the Deputy all; others the letters assigned to them; a
     * confidential letter never by a person it concerns. Scoped first, then the filters. Newest first.
     */
    public function index(ListCorrespondenceRequest $request, ListCorrespondence $action): AnonymousResourceCollection
    {
        return CorrespondenceResource::collection($action->handle($request->viewer(), $request->filters(), $request->perPage()));
    }

    /**
     * Register a letter.
     *
     * CO1: `correspondence.manage` (HR). The number (IN-YYYY-NNNN / OUT-YYYY-NNNN) is gapless per year and direction.
     * Audited (a confidential letter's content is not).
     */
    public function store(StoreCorrespondenceRequest $request, RegisterCorrespondence $action): JsonResponse
    {
        $letter = $action->handle($request->viewer(), $request->validated());

        return (new CorrespondenceResource($letter->load(self::DETAIL)))->response()->setStatusCode(201);
    }

    /**
     * Show a letter.
     *
     * Same visibility as the register; 404 otherwise. `in_reply_to` is present only when you see that letter too.
     */
    public function show(Request $request, Correspondence $correspondence, CorrespondenceAccess $access): CorrespondenceResource
    {
        $access->ensureVisible($this->user($request), $correspondence);

        return new CorrespondenceResource($correspondence->load(self::DETAIL));
    }

    /**
     * Edit a letter.
     *
     * CO1 / CO4: HR only (assignees never edit fields). Only the sent fields change; `concerns` may only grow. A closed
     * letter is read-only (422) until reopened. Audited.
     */
    public function update(UpdateCorrespondenceRequest $request, Correspondence $correspondence, UpdateCorrespondence $action): CorrespondenceResource
    {
        return new CorrespondenceResource($action->handle($request->viewer(), $correspondence, $request->validated())->load(self::DETAIL));
    }

    /**
     * Assign users.
     *
     * HR only. Active accounts with an employee record; never a person a confidential letter concerns (422). The first
     * assignment makes the letter `assigned`. The assignees are notified. Audited.
     */
    public function assign(AssigneesRequest $request, Correspondence $correspondence, AssignCorrespondence $action): CorrespondenceResource
    {
        return new CorrespondenceResource($action->handle($request->viewer(), $correspondence, $request->userIds())->load(self::DETAIL));
    }

    /**
     * Unassign users.
     *
     * HR only. Their access ends at once. Removing the last assignee of an `assigned` letter makes it `registered`. Audited.
     */
    public function unassign(AssigneesRequest $request, Correspondence $correspondence, UnassignCorrespondence $action): CorrespondenceResource
    {
        return new CorrespondenceResource($action->handle($request->viewer(), $correspondence, $request->userIds())->load(self::DETAIL));
    }

    /**
     * Change the status.
     *
     * CO3: HR and the assignees set `in_progress` / `closed`; `in_progress` on a closed letter reopens it (HR only). Audited.
     */
    public function status(ChangeStatusRequest $request, Correspondence $correspondence, ChangeCorrespondenceStatus $action): CorrespondenceResource
    {
        return new CorrespondenceResource($action->handle($request->viewer(), $correspondence, $request->target())->load(self::DETAIL));
    }

    /**
     * Comment on a letter.
     *
     * CO4: HR and the assignees; the CEO / Deputy read only. A closed letter is read-only (422). Audited.
     */
    public function comment(CommentRequest $request, Correspondence $correspondence, AddCorrespondenceComment $action): JsonResponse
    {
        $comment = $action->handle($request->viewer(), $correspondence, $request->string('body')->toString());

        return (new CorrespondenceCommentResource($comment->load('author.employee')))->response()->setStatusCode(201);
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
