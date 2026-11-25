<?php

declare(strict_types=1);

namespace Modules\Store\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Store\Actions\ListItemRequests;
use Modules\Store\Actions\LowerItemRequestLines;
use Modules\Store\Actions\ShowItemRequest;
use Modules\Store\Actions\SubmitItemRequest;
use Modules\Store\Actions\WithdrawItemRequest;
use Modules\Store\Http\Requests\CloseItemRequestRequest;
use Modules\Store\Http\Requests\ListItemRequestsRequest;
use Modules\Store\Http\Requests\LowerLinesRequest;
use Modules\Store\Http\Requests\RequestHandoverRequest;
use Modules\Store\Http\Requests\SubmitItemRequestRequest;
use Modules\Store\Http\Requests\WithdrawItemRequestRequest;
use Modules\Store\Http\Resources\HandoverResource;
use Modules\Store\Http\Resources\ItemRequestResource;
use Modules\Store\Models\ItemRequest;
use Modules\Store\Services\HandoverService;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * @tags Store: item requests
 */
final class ItemRequestController
{
    /**
     * List item requests.
     *
     * `store.view_all` sees all; others their own, those they submitted and their department subtree's.
     * `ready=1` (store.handover): approved requests with something left to hand over, oldest first.
     */
    public function index(ListItemRequestsRequest $request, ListItemRequests $action): AnonymousResourceCollection
    {
        return ItemRequestResource::collection($action->handle(
            $this->user($request),
            $request->statusFilter(),
            $request->optional('employee_id'),
            $request->boolean('ready'),
            $request->perPage(),
        ));
    }

    /**
     * Request items.
     *
     * Personal: for oneself, or by a manager for staff of their subtree (on behalf: the manager step is skipped).
     * Shared custody (`for_department_id`): only the department's manager or its follow-up person (K1). Goes to the
     * department manager, then HR. Nothing leaves the stock until a handover.
     */
    public function store(SubmitItemRequestRequest $request, SubmitItemRequest $action): ItemRequestResource
    {
        /** @status 201 */
        return new ItemRequestResource($action->handle(
            $this->user($request),
            Employee::query()->findOrFail($request->employeeId()),
            $request->optional('for_department_id'),
            $request->lines(),
            $request->optional('reason'),
        ));
    }

    /**
     * Show an item request.
     *
     * The employee, the submitter, their department manager (subtree), `store.view_all` and the step approvers.
     * With lines, handovers, approval steps and timeline.
     */
    public function show(ItemRequest $itemRequest, ShowItemRequest $action): ItemRequestResource
    {
        // M-1 / A.18: hidden → 404, never a 403 that confirms it exists.
        abort_unless(Gate::allows('view', $itemRequest), 404);

        return new ItemRequestResource($action->handle($itemRequest));
    }

    /**
     * Withdraw a pending request.
     *
     * The employee or the submitter.
     */
    public function withdraw(WithdrawItemRequestRequest $request, ItemRequest $itemRequest, WithdrawItemRequest $action): ItemRequestResource
    {
        return new ItemRequestResource($action->handle($itemRequest, $this->user($request), $request->optional('reason')));
    }

    /**
     * Lower line quantities.
     *
     * Only whoever may decide the pending FINAL (HR) step, before approving it (K5): 0 ≤ quantity ≤
     * requested, with an optional note per line. Quantities are never raised.
     */
    public function lower(LowerLinesRequest $request, ItemRequest $itemRequest, LowerItemRequestLines $action): ItemRequestResource
    {
        return new ItemRequestResource($action->handle($itemRequest, $request->changes()));
    }

    /**
     * Close the rest.
     *
     * HR (`store.adjust_stock`): an approved or partially handed-over request is closed with a note;
     * what remains will not be handed over (K5).
     */
    public function close(CloseItemRequestRequest $request, ItemRequest $itemRequest, HandoverService $service, ShowItemRequest $show): ItemRequestResource
    {
        $service->closeRemaining($itemRequest, $request->string('note')->toString());

        return new ItemRequestResource($show->handle($itemRequest->refresh()));
    }

    /**
     * Hand over (part of) a request.
     *
     * `store.handover` (storekeeper). Quantities ≤ what remains per line; partial handovers are allowed. Stock is
     * deducted now (never below zero); returnable items open custody; the receiver must acknowledge (K2).
     */
    public function handover(RequestHandoverRequest $request, ItemRequest $itemRequest, HandoverService $service): JsonResponse
    {
        $handover = $service->forRequest($itemRequest, $request->lines(), $this->user($request), $request->optional('notes'));

        return (new HandoverResource($handover->load(HandoverController::RELATIONS)))->response()->setStatusCode(201);
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        if (! $user instanceof User) {
            throw new AccessDeniedHttpException;
        }

        return $user;
    }
}
