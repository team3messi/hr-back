<?php

declare(strict_types=1);

namespace Modules\Calendar\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Modules\Calendar\Actions\ApproveScheduleOverride;
use Modules\Calendar\Actions\DeleteScheduleOverride;
use Modules\Calendar\Actions\DiscardPendingScheduleOverride;
use Modules\Calendar\Actions\ListScheduleOverrides;
use Modules\Calendar\Actions\SaveScheduleOverride;
use Modules\Calendar\Http\Requests\ListOverridesRequest;
use Modules\Calendar\Http\Requests\RejectOverrideRequest;
use Modules\Calendar\Http\Requests\SaveOverrideRequest;
use Modules\Calendar\Http\Resources\ScheduleOverrideResource;
use Modules\Calendar\Models\ScheduleOverride;
use Modules\Identity\Models\User;

/**
 * @tags Calendar: schedule overrides
 */
final class ScheduleOverrideController
{
    /**
     * List schedule overrides (e.g. Ramadan hours).
     *
     * Requires `schedules.view_all` (hr, administration). Paginated, latest start first.
     */
    public function index(ListOverridesRequest $request, ListScheduleOverrides $action): AnonymousResourceCollection
    {
        return ScheduleOverrideResource::collection($action->handle($request->activeOn(), $request->perPage(), $request->approvalQueueFor()));
    }

    /**
     * Create a schedule override.
     *
     * Requires `schedules.manage` (hr). During its period the override replaces normal schedules
     * for everyone or for the targeted departments (whole subtree) and employees. When several
     * overrides apply to one employee, the most specific wins (employee > nearer department >
     * farther department > everyone; tie: latest start).
     */
    public function store(SaveOverrideRequest $request, SaveScheduleOverride $action): JsonResponse
    {
        $override = $action->handle(
            null,
            $request->overrideAttributes(),
            $request->ids('department_ids'),
            $request->ids('employee_ids'),
            $this->actor($request),
        );

        // 202 while the override waits for a second person, else 201 (two returns so the
        // OpenAPI document lists both).
        if ($override->isPending() || $override->hasPendingChanges()) {
            /** @status 202 */
            return (new ScheduleOverrideResource($override))->response()->setStatusCode(202);
        }

        /** @status 201 */
        return (new ScheduleOverrideResource($override))->response()->setStatusCode(201);
    }

    /**
     * Update a schedule override.
     *
     * Requires `schedules.manage`. `department_ids` / `employee_ids`, when sent, replace that list.
     * Switching to `applies_to_everyone` removes all targets. An edit of an APPLIED override that touches worked hours
     * (past dates, or today after work started, before or after the edit) waits for a second person: 202 with
     * `changes_pending: true` and the proposal in `pending_changes`; the stored version keeps applying until approved.
     * A new edit replaces the proposal. A never-applied pending override is edited directly.
     */
    public function update(SaveOverrideRequest $request, ScheduleOverride $override, SaveScheduleOverride $action): JsonResponse
    {
        $override = $action->handle(
            $override,
            $request->overrideAttributes(),
            $request->ids('department_ids'),
            $request->ids('employee_ids'),
            $this->actor($request),
        );

        // 202 while the change waits for a second person, else 200 (two returns so the
        // OpenAPI document lists both).
        if ($override->isPending() || $override->hasPendingChanges()) {
            /** @status 202 */
            return (new ScheduleOverrideResource($override))->response()->setStatusCode(202);
        }

        /** @status 200 */
        return (new ScheduleOverrideResource($override))->response()->setStatusCode(200);
    }

    /**
     * Approve what waits for a second person.
     *
     * An override covering past dates or today after work started (H-31 / H-33), a proposed edit of an applied one
     * (`changes_pending`: the proposal becomes the applied version) or a deletion (`deletion_pending`: the override is
     * deleted). Another HR member (`schedules.manage`), the CEO or the Deputy CEO; never the person who requested it
     * (403). Attendance is recalculated.
     *
     * @throws ValidationException
     */
    public function approve(Request $request, ScheduleOverride $override, ApproveScheduleOverride $action): ScheduleOverrideResource
    {
        $user = $this->actor($request);
        abort_unless($user instanceof User && ApproveScheduleOverride::mayApprove($user, $override), 403);

        return new ScheduleOverrideResource($action->handle($override, $user));
    }

    /**
     * Reject what waits for a second person.
     *
     * Same people as approve (another `schedules.manage` holder, the CEO or the Deputy; never the requester: 403);
     * `note` required. Only the pending part is discarded: a never-applied pending override is deleted (200 with
     * `data: null`), a proposed edit is cleared or a deletion request cancelled (200 with the applied version).
     * Nothing pending → 422.
     *
     * @response array{data: ScheduleOverrideResource|null}
     */
    public function reject(RejectOverrideRequest $request, ScheduleOverride $override, DiscardPendingScheduleOverride $action): JsonResponse
    {
        $user = $this->actor($request);
        abort_unless($user instanceof User, 403);

        return $this->discarded($action->handle($override, $user, DiscardPendingScheduleOverride::REJECT, $request->string('note')->toString()));
    }

    /**
     * Withdraw your own pending request.
     *
     * Only the person who asked for what waits (a pending override, a proposed edit or a deletion); others 403.
     * Same effects as reject. Nothing pending → 422.
     *
     * @response array{data: ScheduleOverrideResource|null}
     *
     * @throws ValidationException
     */
    public function withdraw(Request $request, ScheduleOverride $override, DiscardPendingScheduleOverride $action): JsonResponse
    {
        $user = $this->actor($request);
        abort_unless($user instanceof User, 403);

        return $this->discarded($action->handle($override, $user, DiscardPendingScheduleOverride::WITHDRAW));
    }

    private function discarded(?ScheduleOverride $override): JsonResponse
    {
        return $override === null ? response()->json(['data' => null]) : (new ScheduleOverrideResource($override))->response();
    }

    /** 202 while the override, or a proposed edit of it, waits for a second person's approval (H-31 / H-32). */
    private function actor(Request $request): ?User
    {
        $user = $request->user();

        return $user instanceof User ? $user : null;
    }

    /**
     * Delete a schedule override.
     *
     * Requires `schedules.manage`. A future-only override is deleted at once (204). An applied override covering a
     * past date, or today after any target's workday started, waits for a second person (202 with
     * `deletion_pending: true`; it keeps applying until another HR member, the CEO or the Deputy approves it through
     * POST …/approve). While a deletion is pending, the override can't be edited (422).
     *
     * @throws ValidationException
     */
    public function destroy(Request $request, ScheduleOverride $override, DeleteScheduleOverride $action): Response|JsonResponse
    {
        Gate::authorize('delete', $override);

        $pending = $action->handle($override, $this->actor($request));

        return $pending === null ? response()->noContent() : (new ScheduleOverrideResource($pending))->response()->setStatusCode(202);
    }
}
