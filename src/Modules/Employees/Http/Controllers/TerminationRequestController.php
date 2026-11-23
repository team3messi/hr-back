<?php

declare(strict_types=1);

namespace Modules\Employees\Http\Controllers;

use Dedoc\Scramble\Attributes\BodyParameter;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Modules\Employees\Actions\CancelTerminationRequest;
use Modules\Employees\Actions\DecideTerminationRequest;
use Modules\Employees\Actions\ListTerminationRequests;
use Modules\Employees\Actions\ShowTerminationRequest;
use Modules\Employees\Http\Requests\ListTerminationRequestsRequest;
use Modules\Employees\Http\Requests\ShowTerminationRequestRequest;
use Modules\Employees\Http\Requests\TerminationRequestActionRequest;
use Modules\Employees\Http\Resources\TerminationRequestResource;
use Modules\Employees\Models\EmployeeTerminationRequest;
use Modules\Identity\Models\User;

/**
 * V19: terminations of protected account holders (hr, system_admin, ceo, deputy_ceo) that HR submitted and that wait
 * for the CEO / Deputy CEO.
 */
final class TerminationRequestController
{
    /**
     * List termination requests, newest first.
     *
     * HR (`employees.manage`), the CEO and the Deputy CEO. A request about the viewer is never listed.
     */
    public function index(ListTerminationRequestsRequest $request, ListTerminationRequests $action): AnonymousResourceCollection
    {
        return TerminationRequestResource::collection($action->handle($this->actor($request), $request->status(), $request->perPage()));
    }

    /**
     * Show one termination request: exactly the row the viewer's list shows (same `abilities`; `current_salary` only for
     * the pending request's decider, each view audited).
     *
     * 404 when the request is not in the viewer's list (the same answer as an unknown id).
     */
    public function show(ShowTerminationRequestRequest $request, string $termination, ShowTerminationRequest $action): TerminationRequestResource
    {
        return new TerminationRequestResource($action->handle($this->actor($request), $termination));
    }

    /**
     * Approve a pending termination request: runs the termination and closes the account (every session revoked).
     *
     * The CEO or the Deputy CEO: the CEO's termination only by the Deputy, the Deputy's only by the CEO; never one's own.
     */
    public function approve(TerminationRequestActionRequest $request, EmployeeTerminationRequest $terminationRequest, DecideTerminationRequest $action): TerminationRequestResource
    {
        $note = $request->input('note');

        return $this->resource($action->approve($terminationRequest, $this->actor($request), is_string($note) ? $note : null));
    }

    /** Reject a pending termination request (`note` required). Same deciders as approve. */
    #[BodyParameter('note', 'Why the request is rejected (shown to the requester).', required: true, type: 'string')]
    public function reject(TerminationRequestActionRequest $request, EmployeeTerminationRequest $terminationRequest, DecideTerminationRequest $action): TerminationRequestResource
    {
        return $this->resource($action->reject($terminationRequest, $this->actor($request), $request->string('note')->toString()));
    }

    /** Withdraw a pending termination request: only the requester. */
    public function cancel(TerminationRequestActionRequest $request, EmployeeTerminationRequest $terminationRequest, CancelTerminationRequest $action): TerminationRequestResource
    {
        return $this->resource($action->handle($terminationRequest, $this->actor($request)));
    }

    private function resource(EmployeeTerminationRequest $termination): TerminationRequestResource
    {
        return new TerminationRequestResource($termination->load(['employee', 'requestedBy']));
    }

    private function actor(ListTerminationRequestsRequest|ShowTerminationRequestRequest|TerminationRequestActionRequest $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
