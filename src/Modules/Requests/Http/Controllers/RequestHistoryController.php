<?php

declare(strict_types=1);

namespace Modules\Requests\Http\Controllers;

use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Modules\Identity\Models\User;
use Modules\Requests\Actions\ListEmployeeRequestHistory;
use Modules\Requests\Http\Requests\RequestHistoryRequest;
use Modules\Requests\Http\Resources\RequestHistoryEntryResource;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** @tags Requests */
final class RequestHistoryController
{
    /**
     * An employee's request history.
     *
     * One newest-first timeline (cursor pagination: follow `links.next` / `meta.next_cursor`) of the employee's leave,
     * hourly leave, administrative needs, item requests, fingerprint corrections, memos and fault reports (never
     * complaints), with status, pending step, submitter, final decision and outcome. The employee and their CURRENT
     * managers (subtree; after a transfer the new manager sees the history, the old one no longer does) see every
     * type, fault reports only when filed in a department they manage. Org-wide viewers see only the types of the
     * view-all permissions they hold (leave.view_all → leave; requests.view_all → administrative needs;
     * store.view_all → item requests; attendance.view_all → fingerprint corrections; memos.view_all → memos;
     * fault_reports.manage → fault reports). Anyone else gets 404. Decision notes are those of the request's own
     * approval timeline. No reasons, descriptions or attachments are listed.
     *
     * @throws NotFoundHttpException
     */
    public function index(RequestHistoryRequest $request, ListEmployeeRequestHistory $action): AnonymousResourceCollection
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return RequestHistoryEntryResource::collection($action->handle(
            $request->employee(),
            $user,
            $request->types(),
            $request->statusFilter(),
            $request->fromDate(),
            $request->toDate(),
            $request->integer('per_page', 20),
        ));
    }
}
