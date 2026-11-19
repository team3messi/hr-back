<?php

declare(strict_types=1);

namespace Modules\Calendar\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Calendar\Models\ScheduleAssignment;

/** @mixin ScheduleAssignment */
final class ScheduleAssignmentResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'work_schedule_id' => $this->work_schedule_id,
            'work_schedule' => $this->whenLoaded('schedule', fn (): array => ['id' => $this->schedule->id, 'name' => $this->schedule->name]),
            'scope' => $this->scope,
            'department_id' => $this->department_id,
            'department' => $this->whenLoaded('department', fn (): ?array => $this->department === null ? null : ['id' => $this->department->id, 'name' => $this->department->name]),
            'employee_id' => $this->employee_id,
            'employee' => $this->whenLoaded('employee', fn (): ?array => $this->employee === null ? null : [
                'id' => $this->employee->id,
                'employee_number' => $this->employee->employee_number,
                'full_name_ar' => $this->employee->full_name_ar,
                'full_name_en' => $this->employee->full_name_en,
            ]),
            /** Y-m-d */
            'effective_from' => $this->effective_from->toDateString(),
            /** Y-m-d, null = open-ended. */
            'effective_to' => $this->effective_to?->toDateString(),
        ];
    }
}
