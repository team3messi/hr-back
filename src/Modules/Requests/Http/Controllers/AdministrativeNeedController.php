<?php

declare(strict_types=1);

namespace Modules\Requests\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Requests\Actions\ListAdministrativeNeeds;
use Modules\Requests\Actions\ShowAdministrativeNeed;
use Modules\Requests\Actions\SubmitAdministrativeNeed;
use Modules\Requests\Actions\WithdrawAdministrativeNeed;
use Modules\Requests\Http\Requests\ListAdministrativeNeedsRequest;
use Modules\Requests\Http\Requests\SubmitAdministrativeNeedRequest;
use Modules\Requests\Http\Requests\WithdrawAdministrativeNeedRequest;
use Modules\Requests\Http\Resources\AdministrativeNeedResource;
use Modules\Requests\Models\AdministrativeNeed;

/**
 * @tags Requests: administrative needs
 */
final class AdministrativeNeedController
{
    /**
     * List administrative needs.
     *
     * Own needs, those I submitted, and those of employees in departments I manage (subtree);
     * `requests.view_all` (HR, Administration) sees all. Needs waiting for my decision are in `approvals/inbox`.
     */
    public function index(ListAdministrativeNeedsRequest $request, ListAdministrativeNeeds $action): AnonymousResourceCollection
    {
        return AdministrativeNeedResource::collection($action->handle(
            $this->user($request),
            $request->status(),
            $request->employeeId(),
            $request->mineOnly(),
            $request->perPage(),
            $request->filters(),
        ));
    }

    /**
     * Submit an administrative need.
     *
     * For myself, or on behalf of an employee I manage (`employee_id`; the manager step is then skipped, D4).
     * Goes to the department manager, then Administration, which completes it (optional note) or rejects it
     * (reason required) through `approval-steps/{id}/approve|reject`. Optional attachment (multipart).
     */
    public function store(SubmitAdministrativeNeedRequest $request, SubmitAdministrativeNeed $action): AdministrativeNeedResource
    {
        $employee = $request->targetEmployee();
        abort_unless($employee instanceof Employee, 403);

        /** @status 201 */

        return new AdministrativeNeedResource($action->handle(
            $this->user($request),
            $employee,
            $request->title(),
            $request->description(),
            $request->attachment(),
        ));
    }

    /**
     * Show an administrative need with its approval steps and timeline.
     */
    public function show(AdministrativeNeed $administrativeNeed, ShowAdministrativeNeed $action): AdministrativeNeedResource
    {
        // M-1 / A.18: hidden → 404, never a 403 that confirms it exists.
        abort_unless(Gate::allows('view', $administrativeNeed), 404);

        return new AdministrativeNeedResource($action->handle($administrativeNeed));
    }

    /**
     * Withdraw a pending administrative need.
     *
     * The requester or the submitter, while pending (422 once decided).
     */
    public function withdraw(WithdrawAdministrativeNeedRequest $request, AdministrativeNeed $administrativeNeed, WithdrawAdministrativeNeed $action): AdministrativeNeedResource
    {
        return new AdministrativeNeedResource($action->handle($administrativeNeed, $this->user($request), $request->reason()));
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        abort_unless($user instanceof User, 401);

        return $user;
    }
}
