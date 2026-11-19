<?php

declare(strict_types=1);

namespace Modules\Calendar\Http\Controllers;

use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Modules\Calendar\Actions\DeleteScheduleOverride;
use Modules\Calendar\Actions\ListScheduleOverrides;
use Modules\Calendar\Actions\SaveScheduleOverride;
use Modules\Calendar\Http\Requests\ListOverridesRequest;
use Modules\Calendar\Http\Requests\SaveOverrideRequest;
use Modules\Calendar\Http\Resources\ScheduleOverrideResource;
use Modules\Calendar\Models\ScheduleOverride;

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
        return ScheduleOverrideResource::collection($action->handle($request->activeOn(), $request->perPage()));
    }

    /**
     * Create a schedule override.
     *
     * Requires `schedules.manage` (hr). During its period the override replaces normal schedules
     * for everyone or for the targeted departments (whole subtree) and employees. When several
     * overrides apply to one employee, the most specific wins (employee > nearer department >
     * farther department > everyone; tie: latest start).
     */
    public function store(SaveOverrideRequest $request, SaveScheduleOverride $action): ScheduleOverrideResource
    {
        return new ScheduleOverrideResource($action->handle(
            null,
            $request->overrideAttributes(),
            $request->ids('department_ids'),
            $request->ids('employee_ids'),
        ));
    }

    /**
     * Update a schedule override.
     *
     * Requires `schedules.manage`. `department_ids` / `employee_ids`, when sent, replace that list.
     * Switching to `applies_to_everyone` removes all targets.
     */
    public function update(SaveOverrideRequest $request, ScheduleOverride $override, SaveScheduleOverride $action): ScheduleOverrideResource
    {
        return new ScheduleOverrideResource($action->handle(
            $override,
            $request->overrideAttributes(),
            $request->ids('department_ids'),
            $request->ids('employee_ids'),
        ));
    }

    /**
     * Delete a schedule override.
     *
     * Requires `schedules.manage`.
     */
    public function destroy(ScheduleOverride $override, DeleteScheduleOverride $action): Response
    {
        Gate::authorize('delete', $override);

        $action->handle($override);

        return response()->noContent();
    }
}
