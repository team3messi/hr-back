<?php

declare(strict_types=1);

namespace Modules\Calendar\Http\Controllers;

use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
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
     * Show a work schedule with its hours per weekday.
     *
     * Requires `schedules.view_all`.
     */
    public function show(WorkSchedule $schedule): WorkScheduleResource
    {
        Gate::authorize('view', $schedule);

        return new WorkScheduleResource($schedule->load('days'));
    }

    /**
     * Create a work schedule.
     *
     * Requires `schedules.manage` (hr). Hours cannot be placed on a weekend day (settings).
     * A normal shift must end after it starts; a night shift (`crosses_midnight`) ends before its
     * start time, on the next day.
     */
    public function store(SaveScheduleRequest $request, SaveWorkSchedule $action): WorkScheduleResource
    {
        return new WorkScheduleResource($action->handle(null, $request->scheduleAttributes(), $request->days()));
    }

    /**
     * Update a work schedule.
     *
     * Requires `schedules.manage`. When `days` is sent it replaces all days; omitted = unchanged.
     */
    public function update(SaveScheduleRequest $request, WorkSchedule $schedule, SaveWorkSchedule $action): WorkScheduleResource
    {
        return new WorkScheduleResource($action->handle($schedule, $request->scheduleAttributes(), $request->days()));
    }

    /**
     * Delete a work schedule.
     *
     * Requires `schedules.manage`. Blocked (422) while any assignment or override uses it.
     */
    public function destroy(WorkSchedule $schedule, DeleteWorkSchedule $action): Response
    {
        Gate::authorize('delete', $schedule);

        $action->handle($schedule);

        return response()->noContent();
    }
}
