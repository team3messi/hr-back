<?php

declare(strict_types=1);

namespace Modules\Attendance\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Attendance\Models\AttendanceDay;

/** @mixin AttendanceDay */
final class AttendanceDayResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            /** Y-m-d */
            'date' => $this->date->toDateString(),
            /** present | absent | incomplete | on_leave | holiday | weekend | not_scheduled */
            'status' => $this->status,
            /** Absence covered by leave or an approved correction (T2). */
            'is_excused' => $this->is_excused,
            /** ISO 8601 */
            'scheduled_start' => $this->scheduled_start?->toIso8601String(),
            'scheduled_end' => $this->scheduled_end?->toIso8601String(),
            'first_in' => $this->first_in?->toIso8601String(),
            'last_out' => $this->last_out?->toIso8601String(),
            /** Null when unknown (incomplete day, T4). */
            'worked_minutes' => $this->worked_minutes,
            'late_minutes' => $this->late_minutes,
            'early_leave_minutes' => $this->early_leave_minutes,
            'overtime_minutes' => $this->overtime_minutes,
            /** Lateness / early leave covered by approved hourly leave. */
            'covered_by_leave_minutes' => $this->covered_by_leave_minutes,
            'computed_at' => $this->computed_at->toIso8601String(),
        ];
    }
}
