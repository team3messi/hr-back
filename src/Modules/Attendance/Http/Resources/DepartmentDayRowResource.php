<?php

declare(strict_types=1);

namespace Modules\Attendance\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Attendance\Models\AttendanceDay;
use Modules\Employees\Models\Employee;

/**
 * One employee's row in the department day view.
 *
 * @mixin Employee
 */
final class DepartmentDayRowResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $day = $this->resource->getRelationValue('attendanceDayOn');

        return [
            'employee' => [
                'id' => $this->id,
                'employee_number' => $this->employee_number,
                'name' => $this->translatedName(),
                'department_id' => $this->department_id,
            ],
            /** Null when the day has not been computed yet. */
            'day' => $day instanceof AttendanceDay ? new AttendanceDayResource($day) : null,
        ];
    }
}
