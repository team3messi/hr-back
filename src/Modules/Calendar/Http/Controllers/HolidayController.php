<?php

declare(strict_types=1);

namespace Modules\Calendar\Http\Controllers;

use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Modules\Calendar\Actions\DeleteHoliday;
use Modules\Calendar\Actions\ListHolidays;
use Modules\Calendar\Actions\SaveHoliday;
use Modules\Calendar\Http\Requests\ListHolidaysRequest;
use Modules\Calendar\Http\Requests\SaveHolidayRequest;
use Modules\Calendar\Http\Resources\HolidayResource;
use Modules\Calendar\Models\Holiday;

/**
 * @tags Calendar: holidays
 */
final class HolidayController
{
    /**
     * List official holidays.
     *
     * Any logged-in user. Paginated, by start date. With `year`, yearly-repeating holidays entered
     * in an earlier year are included with their stored dates; use `calendar/working-days` for the
     * actual dates in a period.
     */
    public function index(ListHolidaysRequest $request, ListHolidays $action): AnonymousResourceCollection
    {
        return HolidayResource::collection($action->handle($request->year(), $request->perPage()));
    }

    /**
     * Create a holiday.
     *
     * Requires `schedules.manage` (hr). Company-wide full days; single day (omit `ends_on`) or range.
     * A holiday on a weekend day is stored as-is (no compensation day).
     */
    public function store(SaveHolidayRequest $request, SaveHoliday $action): HolidayResource
    {
        /** @status 201 */
        return new HolidayResource($action->handle(null, $request->holidayAttributes()));
    }

    /**
     * Update a holiday.
     *
     * Requires `schedules.manage`.
     */
    public function update(SaveHolidayRequest $request, Holiday $holiday, SaveHoliday $action): HolidayResource
    {
        return new HolidayResource($action->handle($holiday, $request->holidayAttributes()));
    }

    /**
     * Delete a holiday.
     *
     * Requires `schedules.manage`.
     */
    public function destroy(Holiday $holiday, DeleteHoliday $action): Response
    {
        Gate::authorize('delete', $holiday);

        $action->handle($holiday);

        return response()->noContent();
    }
}
