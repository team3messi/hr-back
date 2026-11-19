<?php

declare(strict_types=1);

namespace Modules\Calendar\Http\Controllers;

use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Modules\Calendar\Http\Requests\WorkingDaysRequest;
use Modules\Calendar\Http\Resources\CalendarDayResource;
use Modules\Calendar\Services\WorkCalendar;

/**
 * @tags Calendar: working days
 */
final class WorkingDaysController
{
    /**
     * Company calendar for a date range.
     *
     * Any logged-in user. Returns every date from `from` to `to` (inclusive, max 366 days) with its
     * weekend / holiday / working-day status. Not paginated: the range is bounded.
     */
    public function __invoke(WorkingDaysRequest $request, WorkCalendar $calendar): AnonymousResourceCollection
    {
        return CalendarDayResource::collection($calendar->daysBetween($request->from(), $request->to()));
    }
}
