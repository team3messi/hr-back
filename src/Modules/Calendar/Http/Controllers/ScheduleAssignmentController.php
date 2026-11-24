<?php

declare(strict_types=1);

namespace Modules\Calendar\Http\Controllers;

use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Modules\Calendar\Actions\DeleteScheduleAssignment;
use Modules\Calendar\Actions\ListScheduleAssignments;
use Modules\Calendar\Actions\SaveScheduleAssignment;
use Modules\Calendar\Http\Requests\ListAssignmentsRequest;
use Modules\Calendar\Http\Requests\SaveAssignmentRequest;
use Modules\Calendar\Http\Resources\ScheduleAssignmentResource;
use Modules\Calendar\Models\ScheduleAssignment;

/**
 * @tags Calendar: schedule assignments
 */
final class ScheduleAssignmentController
{
    /**
     * List schedule assignments.
     *
     * Requires `schedules.view_all` (hr, administration). Paginated, newest effective_from first.
     */
    public function index(ListAssignmentsRequest $request, ListScheduleAssignments $action): AnonymousResourceCollection
    {
        return ScheduleAssignmentResource::collection($action->handle(
            $request->scopeFilter(),
            $request->optionalString('department_id'),
            $request->optionalString('employee_id'),
            $request->optionalString('work_schedule_id'),
            $request->optionalString('active_on'),
            $request->perPage(),
        ));
    }

    /**
     * Assign a schedule to the company, a department or an employee.
     *
     * Requires `schedules.manage` (hr). Precedence when resolving: employee > department (nearest
     * ancestor) > company. Effective ranges for the same target may not overlap; the schedule
     * must be active.
     */
    public function store(SaveAssignmentRequest $request, SaveScheduleAssignment $action): ScheduleAssignmentResource
    {
        /** @status 201 */
        return new ScheduleAssignmentResource($action->handle(null, $request->assignmentAttributes()));
    }

    /**
     * Update a schedule assignment.
     *
     * Requires `schedules.manage`. The resulting state is validated like a new assignment.
     */
    public function update(SaveAssignmentRequest $request, ScheduleAssignment $assignment, SaveScheduleAssignment $action): ScheduleAssignmentResource
    {
        return new ScheduleAssignmentResource($action->handle($assignment, $request->assignmentAttributes()));
    }

    /**
     * Delete a schedule assignment.
     *
     * Requires `schedules.manage`.
     */
    public function destroy(ScheduleAssignment $assignment, DeleteScheduleAssignment $action): Response
    {
        Gate::authorize('delete', $assignment);

        $action->handle($assignment);

        return response()->noContent();
    }
}
