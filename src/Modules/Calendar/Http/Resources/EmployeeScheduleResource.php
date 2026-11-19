<?php

declare(strict_types=1);

namespace Modules\Calendar\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Calendar\Services\EmployeeDaySchedule;

/**
 * @property EmployeeDaySchedule $resource
 */
final class EmployeeScheduleResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $day = $this->resource;
        $resolved = $day->resolved;

        return [
            'employee_id' => $day->employee->id,
            /** Y-m-d */
            'date' => $day->date->toDateString(),
            'is_weekend' => $day->isWeekend,
            'is_holiday' => $day->isHoliday,
            'is_working_day' => $day->isWorkingDay,
            /** Which rule the schedule came from: override, employee, department or company. Null when no rule applies. */
            'source' => $resolved?->source,
            /** The override (when source = override). */
            'override' => $resolved?->override === null ? null : [
                'id' => $resolved->override->id,
                'name' => $resolved->override->name,
                'starts_on' => $resolved->override->starts_on->toDateString(),
                'ends_on' => $resolved->override->ends_on->toDateString(),
            ],
            /** The assignment (when source = employee, department or company). */
            'assignment' => $resolved?->assignment === null ? null : [
                'id' => $resolved->assignment->id,
                'scope' => $resolved->assignment->scope,
                'department_id' => $resolved->assignment->department_id,
                'effective_from' => $resolved->assignment->effective_from->toDateString(),
                'effective_to' => $resolved->assignment->effective_to?->toDateString(),
            ],
            'schedule' => $resolved === null ? null : new WorkScheduleResource($resolved->schedule),
            /** The schedule's hours version in effect on this date; null when it has none yet. */
            'version' => $day->version === null ? null : WorkScheduleResource::version($day->version),
            /** Hours on this date; null on non-working days or when the schedule has no hours that weekday. */
            'hours' => $day->hours === null ? null : [
                /** ISO 8601 date-time. */
                'starts_at' => $day->hours->startsAt->toIso8601String(),
                /** ISO 8601 date-time (next day for a night shift). */
                'ends_at' => $day->hours->endsAt->toIso8601String(),
                'crosses_midnight' => $day->hours->crossesMidnight,
                'duration_minutes' => $day->hours->durationInMinutes(),
            ],
        ];
    }
}
