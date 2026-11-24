<?php

declare(strict_types=1);

namespace Modules\Calendar\Http\Controllers;

use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Modules\Calendar\Actions\DeleteWorkSchedule;
use Modules\Calendar\Actions\ListWorkSchedules;
use Modules\Calendar\Actions\SaveWorkSchedule;
use Modules\Calendar\Http\Requests\ListSchedulesRequest;
use Modules\Calendar\Http\Requests\SaveScheduleRequest;
use Modules\Calendar\Http\Resources\WorkScheduleResource;
use Modules\Calendar\Models\WorkSchedule;

/**
 * @tags Calendar: schedules
 */
final class WorkScheduleController
{
    /**
     * List work schedules.
     *
     * Requires `schedules.view_all` (hr, administration). Paginated.
     */
    public function index(ListSchedulesRequest $request, ListWorkSchedules $action): AnonymousResourceCollection
    {
        return WorkScheduleResource::collection($action->handle($request->isActiveFilter(), $request->perPage()));
    }

    /**
     * Show a work schedule with its current hours and all hour versions.
     *
     * Requires `schedules.view_all`.
     */
    public function show(WorkSchedule $schedule): WorkScheduleResource
    {
        Gate::authorize('view', $schedule);

        return new WorkScheduleResource($schedule->load(['currentVersion.days', 'versions.days']));
    }

    /**
     * Create a work schedule.
     *
     * Requires `schedules.manage` (hr). Creates the first hours version, effective from `effective_from`
     * (default today). Hours cannot be placed on a weekend day (settings). A normal shift must end after
     * it starts; a night shift (`crosses_midnight`) ends before its start time, on the next day, and
     * not after the next weekday's start time.
     */
    public function store(SaveScheduleRequest $request, SaveWorkSchedule $action): WorkScheduleResource
    {
        /** @status 201 */
        return new WorkScheduleResource($action->handle(null, $request->scheduleAttributes(), $request->days(), $request->effectiveFrom()));
    }

    /**
     * Update a work schedule.
     *
     * Requires `schedules.manage`. Sending `days` (the full set) requires `effective_from` and creates a
     * new hours version from that date (or replaces the version starting on that date); earlier dates
     * keep their hours. Once the schedule is used by an assignment or override, `effective_from` must
     * be today or later. Omit `days` to leave the hours unchanged.
     */
    public function update(SaveScheduleRequest $request, WorkSchedule $schedule, SaveWorkSchedule $action): WorkScheduleResource
    {
        return new WorkScheduleResource($action->handle($schedule, $request->scheduleAttributes(), $request->days(), $request->effectiveFrom()));
    }

    /**
     * Delete a work schedule.
     *
     * Requires `schedules.manage`. Blocked (422) while any assignment or override uses it.
     *
     * @throws ValidationException
     */
    public function destroy(WorkSchedule $schedule, DeleteWorkSchedule $action): Response
    {
        Gate::authorize('delete', $schedule);

        $action->handle($schedule);

        return response()->noContent();
    }
}
